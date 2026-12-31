<?php

namespace Tests\Feature;

use App\Models\User;
use App\Phones\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\FakePhone;
use Tests\TestCase;

class SendingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->tenant, $this->owner] = $this->account('Yes Bet');
        $this->freezeSecond();
    }

    private function account(string $name): array
    {
        $id = DB::table('tenants')->insertGetId(['name' => $name] + Login::fresh($name));

        return [$id, User::factory()->create(['tenant_id' => $id, 'role' => 'owner'])];
    }

    private function phone(string $install, array $sims = [1 => 'ethio'], ?int $tenant = null): FakePhone
    {
        $t = DB::table('tenants')->find($tenant ?? $this->tenant);
        $p = new FakePhone($this, $install, $sims);
        $p->connect($t->phone_username, decrypt($t->phone_password))->assertOk();
        $p->sync()->assertOk();

        return $p;
    }

    private function numbers(int $n, string $prefix = '+2519'): string
    {
        return implode("\n", array_map(fn ($i) => $prefix.str_pad((string) $i, 8, '0', STR_PAD_LEFT), range(1, $n)));
    }

    private function send(string $numbers, array $more = [])
    {
        return $this->actingAs($this->owner)->postJson('/console/sends', $more + ['body' => 'Hello', 'numbers' => $numbers, 'key' => (string) Str::uuid(),
            'sims' => DB::table('sims as s')->join('devices as d', 'd.id', 's.device_id')->where('d.tenant_id', $this->tenant)->pluck('s.id')->all()]);
    }

    private function counts(int $id): array
    {
        return DB::table('texts')->where('send_id', $id)->selectRaw('status,count(*) as n')->groupBy('status')->pluck('n', 'status')->all();
    }

    /** Let time pass with every phone working. */
    private function run_phones(array $phones, int $rounds, int $seconds = 10): void
    {
        for ($i = 0; $i < $rounds; $i++) {
            foreach ($phones as $p) {
                $p->sync()->assertOk();
                $p->work();
            }
            $this->travel($seconds)->seconds();
        }
        foreach ($phones as $p) {
            $p->sync();
        }
    }

    public function test_one_send_is_shared_by_all_phones_and_every_number_gets_exactly_one_text(): void
    {
        $phones = [$this->phone('a', [1 => 'ethio', 2 => 'safaricom']), $this->phone('b'), $this->phone('c')];
        $id = $this->send($this->numbers(200)."\n".$this->numbers(100, '07'))->assertOk()->json('id');
        $this->run_phones($phones, 14);
        $this->assertSame(['sent' => 300], $this->counts($id));
        $all = array_merge(...array_column($phones, 'sent'));
        $this->assertCount(300, $all);
        $this->assertCount(300, array_unique($all));
        foreach ($phones as $p) {
            $this->assertGreaterThan(30, count($p->sent), 'Work should be spread out');
        }
        $this->actingAs($this->owner)->getJson("/console/sends/$id")->assertOk()->assertJsonPath('send.status', 'done')->assertJsonPath('send.sent', 300);
        $this->assertGreaterThan(20, DB::table('sims')->min('rate'), 'Healthy SIMs speed up');
    }

    public function test_each_sim_takes_its_own_network_first(): void
    {
        $p = $this->phone('a', [1 => 'ethio', 2 => 'safaricom']);
        $this->send($this->numbers(50)."\n".$this->numbers(50, '+2517'))->assertOk();
        $p->sync();
        foreach ($p->held as $job) {
            $this->assertStringStartsWith($job['sub'] === 1 ? '+2519' : '+2517', $job['to']);
        }
        $this->assertNotEmpty($p->held);
    }

    public function test_a_phone_that_dies_is_dropped_and_the_others_finish_without_duplicates(): void
    {
        $a = $this->phone('a');
        $b = $this->phone('b');
        $id = $this->send($this->numbers(60))->json('id');
        $a->sync();
        $this->assertNotEmpty($a->held);
        $stuck = count($a->held); // Phone A is switched off here and never answers again.
        $this->run_phones([$b], 30);
        $this->assertSame(60 - $stuck, count($b->sent));
        $this->assertEquals(['sent' => 60 - $stuck, 'unconfirmed' => $stuck], $this->counts($id));
        $this->assertSame('offline', $this->getJson('/console/phones')->json('phones.0.sims.0.state'));

        // Phone A comes back: some went out before it died, the rest were never started.
        $sent = array_splice($a->held, 0, 4);
        foreach ($sent as $j) {
            $a->results[] = ['id' => $j['id'], 'lease' => $j['lease'], 'state' => 'sent', 'code' => -1];
        }
        $a->released = array_map(fn ($j) => ['id' => $j['id'], 'lease' => $j['lease']], $a->held);
        $a->held = [];
        DB::table('sends')->where('id', $id)->update(['status' => 'sending']);
        $this->run_phones([$a, $b], 6);
        $this->assertSame(['sent' => 60], $this->counts($id));
    }

    public function test_a_failing_sim_is_rested_and_its_texts_go_out_through_another_sim(): void
    {
        $bad = $this->phone('bad');
        $good = $this->phone('good');
        $bad->behaviour[1] = fn () => ['state' => 'failed', 'code' => 1];
        $id = $this->send($this->numbers(80))->json('id');
        $this->run_phones([$bad, $good], 20);
        $this->assertSame(['sent' => 80], $this->counts($id));
        $this->assertCount(80, array_unique($good->sent));
        $sim = collect($this->getJson('/console/phones')->json('phones'))->firstWhere('name', 'Phone bad')['sims'][0];
        $this->assertStringContainsString('balance', $sim['note']);
        $this->assertLessThan(40, DB::table('texts')->where('tries', '>', 0)->count(), 'The bad SIM must be cut off quickly');
    }

    public function test_no_signal_holds_texts_without_failing_them_then_continues(): void
    {
        $p = $this->phone('a');
        $p->behaviour[1] = fn () => ['state' => 'failed', 'code' => 4];
        $id = $this->send($this->numbers(10))->json('id');
        $this->run_phones([$p], 60, 30); // half an hour without signal
        $this->assertSame(['queued' => 10], $this->counts($id));
        $this->assertStringContainsString('Waiting', $this->actingAs($this->owner)->getJson("/console/sends/$id")->json('send.notice'));
        $p->behaviour = [];
        $this->run_phones([$p], 130, 30);
        $this->assertSame(['sent' => 10], $this->counts($id));
    }

    public function test_a_failed_text_is_resent_three_times_then_reported_and_can_be_retried(): void
    {
        $p = $this->phone('a');
        $tries = 0;
        $p->behaviour[1] = function ($job) use (&$tries) {
            if ($job['to'] !== '+251900000001') {
                return ['state' => 'sent', 'code' => -1];
            }
            $tries++;

            return ['state' => 'failed', 'code' => 1, 'modem' => 50];
        };
        $id = $this->send($this->numbers(5))->json('id');
        $this->run_phones([$p], 40, 30);
        $this->assertSame(4, $tries);
        $this->assertEquals(['sent' => 4, 'failed' => 1], $this->counts($id));
        $this->actingAs($this->owner)->getJson("/console/sends/$id")->assertJsonPath('send.status', 'done')->assertJsonPath('reasons.0.n', 1);
        $p->behaviour = [];
        $this->postJson("/console/sends/$id", ['action' => 'retry_failed'])->assertOk();
        $this->run_phones([$p], 10, 30);
        $this->assertSame(['sent' => 5], $this->counts($id));
        $this->postJson("/console/sends/$id", ['action' => 'retry_failed'])->assertConflict();
    }

    public function test_unknown_results_are_never_resent_automatically(): void
    {
        $p = $this->phone('a');
        $p->behaviour[1] = fn () => ['state' => 'unknown'];
        $id = $this->send($this->numbers(3))->json('id');
        $this->run_phones([$p], 10);
        $this->assertSame(['unconfirmed' => 3], $this->counts($id));
        $p->behaviour = [];
        $this->actingAs($this->owner)->postJson("/console/sends/$id", ['action' => 'resend_unconfirmed'])->assertOk();
        $this->run_phones([$p], 3);
        $this->assertSame(['sent' => 3], $this->counts($id));
    }

    public function test_repeated_and_stale_results_change_nothing(): void
    {
        $p = $this->phone('a');
        $id = $this->send($this->numbers(1))->json('id');
        $p->sync();
        $p->work();
        $again = $p->results;
        $p->sync()->assertOk();
        $again[0]['state'] = 'failed';
        $again[0]['code'] = 1;
        $p->results = $again;
        $p->sync()->assertOk();
        $this->assertSame(['sent' => 1], $this->counts($id));
        $this->assertSame(0, DB::table('texts')->value('tries'));
    }

    public function test_only_chosen_sims_send_and_the_choice_can_change_while_sending(): void
    {
        $a = $this->phone('a');
        $b = $this->phone('b');
        $sims = DB::table('sims')->orderBy('id')->pluck('id');
        $id = $this->send($this->numbers(60), ['sims' => [$sims[0]]])->json('id');
        $this->run_phones([$a, $b], 2);
        $this->assertSame([], $b->sent);
        $this->actingAs($this->owner)->postJson("/console/sends/$id", ['action' => 'sims', 'sims' => [$sims[1]]])->assertOk();
        $before = count($a->sent) + count($a->held); // What the phone already holds still goes out.
        $this->run_phones([$a, $b], 12);
        $this->assertSame($before, count($a->sent));
        $this->assertSame(['sent' => 60], $this->counts($id));
    }

    public function test_pause_resume_cancel_schedule_and_quiet_hours(): void
    {
        $p = $this->phone('a');
        $id = $this->send($this->numbers(40))->json('id');
        $this->actingAs($this->owner)->postJson("/console/sends/$id", ['action' => 'pause'])->assertOk();
        $p->sync();
        $this->assertSame([], $p->held);
        $this->postJson("/console/sends/$id", ['action' => 'resume'])->assertOk();
        $p->sync();
        $p->work();
        $this->postJson("/console/sends/$id", ['action' => 'cancel'])->assertOk();
        $this->run_phones([$p], 3);
        $this->assertSame(10, $this->counts($id)['sent']);
        $this->assertSame(30, $this->counts($id)['cancelled']);

        $later = $this->send($this->numbers(2), ['starts_at' => now()->addHour()->toIso8601String()])->json('id');
        $p->sync();
        $this->assertSame([], $p->held);
        $this->getJson("/console/sends/$later")->assertJsonPath('send.status', 'scheduled');
        $this->travel(61)->minutes();
        $p->sync();
        $this->run_phones([$p], 2);
        $this->assertSame(['sent' => 2], $this->counts($later));

        // Off by default, so nights are fine. When on, sending waits and then goes on by itself.
        $this->travelTo(now('Africa/Addis_Ababa')->setTime(23, 0)->utc());
        $this->actingAs($this->owner)->postJson('/console/quiet', ['on' => true, 'from' => 22, 'to' => 7])->assertOk();
        $night = $this->send($this->numbers(2))->json('id');
        $this->run_phones([$p], 2);
        $this->assertSame(['queued' => 2], $this->counts($night));
        $this->actingAs($this->owner)->postJson('/console/quiet', ['on' => false])->assertOk();
        $this->run_phones([$p], 2);
        $this->assertSame(['sent' => 2], $this->counts($night));
    }

    public function test_phones_belong_to_one_tenant_only(): void
    {
        [$other, $boss] = $this->account('Sun Bet');
        $mine = $this->phone('a');
        $t = DB::table('tenants')->find($other);
        (new FakePhone($this, 'a', [1 => 'ethio']))->connect($t->phone_username, decrypt($t->phone_password))->assertConflict();
        $theirs = $this->phone('b', [1 => 'ethio'], $other);
        $foreign = DB::table('sims')->orderByDesc('id')->value('id');
        $this->send($this->numbers(5), ['sims' => [$foreign]])->assertUnprocessable();
        $id = $this->send($this->numbers(5))->json('id');
        $theirs->sync();
        $this->assertSame([], $theirs->held);
        $device = DB::table('devices')->where('tenant_id', $this->tenant)->value('id');
        $group = $this->actingAs($this->owner)->postJson('/console/groups', ['name' => 'VIP', 'numbers' => '0911223344'])->json('id');
        $this->actingAs($boss);
        $this->getJson('/console/phones')->assertJsonCount(1, 'phones');
        $this->postJson("/console/phones/$device", ['action' => 'disconnect'])->assertNotFound();
        $this->postJson('/console/sims/'.DB::table('sims')->min('id'), ['enabled' => false])->assertNotFound();
        foreach (["sends/$id", "sends/$id/numbers", "sends/$id/export", "groups/$group"] as $path) {
            $this->getJson("/console/$path")->assertNotFound();
        }
        $this->postJson("/console/sends/$id", ['action' => 'cancel'])->assertNotFound();
        $this->postJson('/console/sends', ['body' => 'x', 'groups' => [$group], 'sims' => [$foreign], 'key' => (string) Str::uuid()])->assertUnprocessable();
        // Another tenant's phone cannot report on, or hand back, this tenant's texts.
        $mine->sync();
        $theirs->results = array_map(fn ($j) => ['id' => $j['id'], 'lease' => $j['lease'], 'state' => 'sent', 'code' => -1], $mine->held);
        $theirs->sync()->assertOk();
        $this->assertSame(['sending' => 5], $this->counts($id));
        // After disconnecting, the same phone may join the other tenant.
        $this->withToken($mine->token)->postJson('/api/phone/disconnect')->assertOk();
        $mine->sync()->assertUnauthorized();
        (new FakePhone($this, 'a', [1 => 'ethio']))->connect($t->phone_username, decrypt($t->phone_password))->assertOk();
    }

    public function test_connecting_is_simple_and_wrong_details_are_refused(): void
    {
        $login = $this->actingAs($this->owner)->getJson('/console/phone-login')->assertOk()->json();
        $p = new FakePhone($this, 'a', [1 => 'ethio']);
        $p->connect($login['username'], 'wrong')->assertUnauthorized();
        $p->connect('nobody', $login['password'])->assertUnauthorized();
        $p->connect(' '.strtoupper($login['username']).' ', strtoupper(str_replace('-', ' ', $login['password'])))->assertOk();
        $first = $p->token;
        $p->connect($login['username'], $login['password'])->assertOk();
        $this->assertSame(1, DB::table('devices')->count(), 'Reconnecting keeps the same phone');
        $this->withToken($first)->postJson('/api/phone/stop', ['phone' => '0911223344'])->assertUnauthorized();
        $new = $this->actingAs($this->owner)->postJson('/console/phone-login')->assertOk()->json('password');
        $this->assertSame(json_decode(file_get_contents(public_path('lalasms.json')))->code, $p->sync()->assertOk()->json('latest'), 'The phone hears about the newest app');
        $q = new FakePhone($this, 'b', [1 => 'ethio']);
        $q->connect($login['username'], $login['password'])->assertUnauthorized();
        $q->connect($login['username'], $new)->assertOk();
        DB::table('tenants')->where('id', $this->tenant)->update(['active' => false]);
        $p->sync()->assertUnauthorized();
    }

    public function test_stop_replies_and_blocked_numbers_are_never_texted(): void
    {
        $p = $this->phone('a');
        $this->actingAs($this->owner)->postJson('/console/blocked', ['numbers' => '0900000001'])->assertOk();
        $id = $this->send($this->numbers(3), ['starts_at' => now()->addMinute()->toIso8601String()])->json('id');
        $this->withToken($p->token)->postJson('/api/phone/stop', ['phone' => '0900000002'])->assertOk();
        $this->postJson('/api/phone/stop', ['phone' => '0999999999'])->assertOk();
        $this->assertSame(2, DB::table('suppressions')->count());
        $this->travel(2)->minutes();
        $p->sync();
        $this->run_phones([$p], 2);
        $this->assertSame(['+251900000003'], $p->sent);
        $this->assertEquals(['blocked' => 2, 'sent' => 1], $this->counts($id));
    }

    public function test_numbers_are_read_from_text_and_files(): void
    {
        $this->actingAs($this->owner);
        $this->postJson('/console/numbers/check', ['numbers' => "0911 22 33 44\n911223344, +251711223344;251922334455 0933445566\nhello\n12345"])
            ->assertJson(['valid' => 4, 'duplicates' => 1, 'invalid' => 2, 'ethio' => 3, 'safaricom' => 1, 'examples' => ['hello', '12345']]);
        $csv = UploadedFile::fake()->createWithContent('list.csv', "name,phone\nAbebe,0911000001\nSara,0711000002\nBad,99\n");
        $this->post('/console/groups', ['name' => 'Players', 'file' => $csv], ['Accept' => 'application/json'])->assertOk()->assertJson(['added' => 2, 'invalid' => 1]);
        $path = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        $w = new Writer;
        $w->openToFile($path);
        $w->addRow(Row::fromValues(['Number']));
        $w->addRow(Row::fromValues([911000003]));
        $w->addRow(Row::fromValues(['0711000002']));
        $w->close();
        $id = $this->getJson('/console/groups')->json('groups.0.id');
        $this->post("/console/groups/$id", ['action' => 'add', 'file' => new UploadedFile($path, 'list.xlsx', null, null, true)], ['Accept' => 'application/json'])->assertOk()->assertJson(['added' => 1, 'valid' => 2]);
        $this->getJson("/console/groups/$id?find=0911000003")->assertJsonCount(1, 'data')->assertJsonPath('data.0.phone', '+251911000003');
        $this->postJson('/console/groups', ['name' => 'Players', 'numbers' => '0911000009'])->assertUnprocessable();
        $this->postJson('/console/groups', ['name' => 'Empty', 'numbers' => 'none'])->assertUnprocessable();
    }

    public function test_the_sample_excel_people_download_can_be_uploaded_again(): void
    {
        copy(public_path('sample-numbers.xlsx'), $path = tempnam(sys_get_temp_dir(), 'x').'.xlsx');
        $this->actingAs($this->owner)->post('/console/numbers/check', ['file' => new UploadedFile($path, 'list.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertOk()->assertJson(['valid' => 5, 'invalid' => 0, 'ethio' => 3, 'safaricom' => 2]);
    }

    public function test_an_excel_file_made_to_hang_the_server_is_refused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('xl/styles.xml', '<styleSheet><numFmts><numFmt numFmtId="164" formatCode="'.str_repeat('[', 50000).'\\]"/></numFmts></styleSheet>');
        $zip->close();
        $this->actingAs($this->owner)->post('/console/groups', ['name' => 'Bad', 'file' => new UploadedFile($path, 'list.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_the_same_tap_twice_sends_once_and_roles_are_enforced(): void
    {
        $this->phone('a');
        $key = (string) Str::uuid();
        $first = $this->send($this->numbers(2), compact('key'))->json('id');
        $this->assertSame($first, $this->send($this->numbers(2), compact('key'))->json('id'));
        $this->send('', [])->assertUnprocessable();
        $sender = User::factory()->create(['tenant_id' => $this->tenant, 'role' => 'sender']);
        $this->actingAs($sender)->getJson('/console/phones')->assertOk();
        $this->getJson('/console/phone-login')->assertForbidden();
        $this->postJson('/console/quiet', ['on' => false])->assertForbidden();
        $this->actingAs(User::factory()->create(['tenant_id' => $this->tenant, 'role' => 'viewer']))->postJson("/console/sends/$first", ['action' => 'cancel'])->assertForbidden();
        $platform = User::factory()->create(['role' => 'owner']);
        $this->actingAs($platform)->getJson('/console/home')->assertForbidden();
        $this->postJson('/console/tenants', ['name' => 'New', 'email' => 'New@example.com', 'password' => 'long enough password'])->assertOk();
        $this->assertNotNull(DB::table('tenants')->where('name', 'New')->value('phone_username'));
        $this->actingAs($this->owner)->getJson('/console/tenants')->assertForbidden();
    }

    public function test_a_large_send_stays_fast(): void
    {
        $phones = array_map(fn ($i) => $this->phone("p$i"), range(1, 10));
        $group = $this->actingAs($this->owner)->postJson('/console/groups', ['name' => 'All', 'numbers' => $this->numbers(100000)])->assertOk()->json('id');
        $t = microtime(true);
        $id = $this->send('', ['groups' => [$group]])->assertOk()->json('id');
        $create = microtime(true) - $t;
        DB::statement('analyze texts');
        if (getenv('SLOW')) {
            DB::listen(fn ($q) => $q->time > 15 && fwrite(STDERR, round($q->time).'ms '.$q->toRawSql()."\n"));
        }
        $t = microtime(true);
        $this->run_phones($phones, 12);
        $sync = (microtime(true) - $t) / 130;
        fwrite(STDERR, sprintf("100,000 numbers queued in %.1fs, %.0f ms per phone contact, %d sent in 2 simulated minutes\n", $create, $sync * 1000, $this->counts($id)['sent']));
        $this->assertLessThan(0.25, $sync);
        $this->assertLessThan(15, $create);
        $all = array_merge(...array_column($phones, 'sent'));
        $this->assertSame(count($all), count(array_unique($all)));
    }
}
