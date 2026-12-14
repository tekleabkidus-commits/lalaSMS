<?php

namespace Tests\Feature;

use App\Domain\Messaging\MessageState;
use App\Domain\Messaging\Simulation;
use App\Domain\Messaging\Text;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MessagingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $tenant;

    private int $assignment;

    private int $contact;

    private array $draft;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = DB::table('tenants')->insertGetId(['name' => 'A', 'balance' => 101, 'price' => 7, 'free_segments' => 1, 'daily_limit' => 10, 'monthly_limit' => 10]);
        $this->owner = User::factory()->create(['role' => 'owner', 'tenant_id' => $this->tenant]);
        $device = DB::table('devices')->insertGetId(['name' => 'test', 'paused' => false, 'health' => '{"local_pause":false,"battery":60}']);
        $sim = DB::table('sims')->insertGetId(['device_id' => $device, 'subscription' => 1, 'slot' => 0, 'approved' => true, 'operator' => 'test', 'per_minute' => 2, 'last_seen' => now()]);
        $this->assignment = DB::table('assignments')->insertGetId(['tenant_id' => $this->tenant, 'sim_id' => $sim]);
        $this->actingAs($this->owner);
        $this->contact = $this->postJson('/console/contacts', ['name' => 'Ada', 'phone' => '0911111111'])->assertOk()->json('id');
        $this->draft = ['name' => 'Test', 'phones' => ['+251911111111', '0911111111'], 'assignment_id' => $this->assignment, 'body' => '{{name}} '.str_repeat('ሀ', 71)];
    }

    private function consent(bool $granted = true)
    {
        $this->postJson('/console/contacts/'.$this->contact, ['granted' => $granted, 'source' => 'test'])->assertOk();
    }

    private function approve(): int
    {
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $id = $this->postJson('/console/campaigns', $this->draft, $headers)->assertOk()->json('id');
        $this->postJson('/console/campaigns', $this->draft, $headers)->assertJson(['id' => $id]);
        $this->postJson("/console/campaigns/$id", ['action' => 'approve'])->assertOk();

        return DB::table('messages')->where('campaign_id', $id)->value('id');
    }

    public function test_named_campaign_has_independent_messages_and_tenant_scoped_history(): void
    {
        $this->consent();
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $name = ['name' => 'Visits'];
        $campaign = $this->postJson('/console/campaigns', $name, $key)->assertOk()->json('id');
        $this->postJson('/console/campaigns', $name, $key)->assertJsonPath('id', $campaign);
        $this->postJson('/console/campaigns', ['name' => 'Different'], $key)->assertConflict();
        $this->assertDatabaseCount('campaign_series', 1);
        $this->assertDatabaseCount('campaigns', 0);
        $this->assertDatabaseCount('messages', 0);

        $path = "/console/campaigns/$campaign/sends";
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'data');
        $first = ['assignment_id' => $this->assignment, 'body' => 'First {{name}}', 'phones' => ['0911111111']];
        $a = $this->postJson($path, $first, $key)->assertOk()->json('id');
        $this->postJson($path, $first, $key)->assertJsonPath('id', $a);
        $this->postJson($path, ['body' => 'changed'] + $first, $key)->assertConflict();
        $this->postJson($path, ['group_name' => 'Group'] + $first, $key)->assertUnprocessable();
        DB::table('contacts')->where('id', $this->contact)->update(['group_name' => 'Group']);
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $second = ['assignment_id' => $this->assignment, 'body' => 'Follow up', 'group_name' => 'Group', 'scheduled_at' => now()->addDay()->toISOString()];
        $b = $this->postJson($path, $second, $key)->assertOk()->json('id');
        $this->postJson("/console/sends/$b", ['action' => 'approve'])->assertJsonPath('status', 'scheduled');
        $this->postJson("/console/sends/$a", ['action' => 'cancel'])->assertJsonPath('status', 'cancelled');
        $this->assertDatabaseHas('messages', ['campaign_id' => $a, 'body' => 'First Ada', 'status' => 'cancelled']);
        $this->assertDatabaseHas('messages', ['campaign_id' => $b, 'body' => 'Follow up', 'status' => 'queued']);
        $this->getJson('/console/campaigns')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.messages', 2);
        $this->getJson('/console/overview')->assertOk()->assertJsonPath('campaigns', 1);
        $this->getJson($path)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.group_name', 'Group')->assertJsonPath('data.1.body', 'First {{name}}');
        $this->getJson("/console/messages?send=$b")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.campaign_id', $campaign);
        $this->getJson("/console/usage?campaign=$campaign")->assertOk()->assertJsonPath('data.0.total', 2);
        $reader = User::factory()->create(['tenant_id' => $this->tenant, 'role' => 'analyst']);
        $this->actingAs($reader)->getJson($path)->assertOk()->assertJsonMissingPath('data.0.body');
        $this->postJson($path, $second, $key)->assertForbidden();
        $other = DB::table('tenants')->insertGetId(['name' => 'Other']);
        $this->actingAs(User::factory()->create(['tenant_id' => $other, 'role' => 'owner']));
        $this->getJson($path)->assertNotFound();
        $this->getJson('/console/campaigns')->assertJsonCount(0, 'data');
        $this->postJson($path, $first, $key)->assertNotFound();
        $this->postJson("/console/sends/$b", ['action' => 'cancel'])->assertNotFound();
    }

    public function test_no_consent_and_late_suppression()
    {
        $id = $this->approve();
        $this->assertDatabaseHas('messages', ['id' => $id, 'status' => 'suppressed']);
        $this->consent();
        $next = $this->approve();
        $this->consent(false);
        self::assertSame('suppressed', app(Simulation::class)->dispatch($next)['status']);
        $this->assertDatabaseCount('ledger', 0);
    }

    public function test_receipt_replay_and_unknown_reconciliation()
    {
        $this->consent();
        $id = $this->approve();
        $this->assertDatabaseCount('messages', 1);
        $this->assertDatabaseHas('messages', ['segments' => 2, 'body' => 'Ada '.str_repeat('ሀ', 71)]);
        $this->postJson("/console/simulate/$id")->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'owner']));
        $attempt = $this->postJson("/console/simulate/$id")->assertOk()->json('attempt_id');
        $this->postJson("/console/simulate/$id")->assertConflict();
        foreach (['unconfirmed', 'unconfirmed', 'sent', 'delivered', 'sent', 'delivered'] as $state) {
            $this->postJson('/console/callback/'.$attempt, compact('state'))->assertOk();
        }
        $this->assertDatabaseHas('messages', ['status' => 'delivered']);
        $this->assertDatabaseCount('receipts', 5);
        $this->assertDatabaseHas('tenants', ['balance' => 94, 'free_segments' => 0]);
        $this->assertDatabaseCount('ledger', 1);
    }

    public function test_rate_and_pause_cancel()
    {
        $this->consent();
        $id = $this->approve();
        $next = $this->approve();
        $campaign = DB::table('messages')->where('id', $id)->value('campaign_id');
        $this->postJson('/console/campaigns/'.$campaign, ['action' => 'pause'])->assertOk();
        $op = User::factory()->create(['role' => 'operator']);
        $this->actingAs($op)->postJson("/console/simulate/$id")->assertConflict();
        $this->actingAs($this->owner)->postJson('/console/campaigns/'.$campaign, ['action' => 'resume'])->assertOk();
        $this->actingAs($op)->postJson("/console/simulate/$id")->assertOk();
        $this->postJson("/console/simulate/$next")->assertStatus(429);
        $this->actingAs($this->owner)->postJson('/console/campaigns/'.$campaign, ['action' => 'cancel'])->assertOk();
        $this->assertDatabaseHas('messages', ['id' => $id, 'status' => 'dispatching']);
    }

    public function test_api_scope_and_foreign_ids()
    {
        $this->consent();
        $id = $this->approve();
        $t = DB::table('tenants')->insertGetId(['name' => 'B']);
        $other = User::factory()->create(['tenant_id' => $t, 'role' => 'owner']);
        $this->actingAs($other)->getJson('/console/messages')->assertJsonCount(0, 'data');
        $this->postJson('/console/contacts/'.$this->contact, ['granted' => true, 'source' => 'test'])->assertNotFound();
        $this->postJson('/console/campaigns', $this->draft, ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable();
        $token = $other->createToken('read', ['reports'], now()->addDay());
        auth()->forgetGuards();
        $this->withToken($token->plainTextToken)->getJson("/api/v1/messages/$id")->assertNotFound();
        $this->getJson('/api/v1/balance')->assertForbidden();
        $token->accessToken->delete();
        auth()->forgetGuards();
        $this->getJson("/api/v1/messages/$id")->assertUnauthorized();
    }

    public function test_csv_and_measurement()
    {
        $csv = UploadedFile::fake()->createWithContent('sample.csv', "phone,name,group\n0911111111,Ada,A\n0912222222,B,A\ninvalid,C,A\n");
        $this->postJson('/console/import', ['file' => $csv])->assertJson(['added' => 1, 'duplicates' => 1, 'invalid_rows' => [4]]);
        self::assertSame(2, Text::measure(str_repeat('^', 81))['segments']);
        self::assertSame(1, Text::measure(str_repeat('ሀ', 70))['segments']);
        self::assertSame(2, Text::measure(str_repeat('😀', 36))['segments']);
    }

    public function test_foreign_contact_constraint()
    {
        $t = DB::table('tenants')->insertGetId(['name' => 'B']);
        $this->expectException(QueryException::class);
        DB::table('consents')->insert(['tenant_id' => $t, 'contact_id' => $this->contact, 'source' => 'bad', 'granted' => true]);
    }

    public function test_reports_are_scoped_and_only_enrolled_device_sees_history()
    {
        $this->consent();
        $id = $this->approve();
        $attempt = app(Simulation::class)->dispatch($id)['attempt_id'];
        $this->getJson('/console/usage?unit=week')->assertOk()->assertJsonPath('data.0.total', 1);
        $this->getJson('/console/notifications')->assertOk();
        $this->getJson('/console/invoices')->assertOk()->assertJsonPath('data.0.minor_units', '7');
        $this->getJson('/console/attempts')->assertOk()->assertJsonPath('data.0.id', $attempt);
        $key = Str::random(64);
        DB::table('devices')->update(['credential' => hash('sha256', $key)]);
        $other = Str::random(64);
        DB::table('devices')->insert(['name' => 'spare', 'credential' => hash('sha256', $other)]);
        $data = ['version' => '0.1', 'local_pause' => true, 'battery' => 40, 'charging' => false, 'sims' => []];
        $this->withToken($other)->postJson('/api/gateway/heartbeat', $data)->assertJsonCount(0, 'simulation_history');
        $this->withToken($key)->postJson('/api/gateway/heartbeat', $data)->assertJsonPath('simulation_history.0.id', $attempt)->assertJsonMissingPath('simulation_history.0.body');
    }

    public function test_wallet_failure_rolls_back_and_disconnect_is_not_retried()
    {
        $this->consent();
        $id = $this->approve();
        DB::table('tenants')->update(['balance' => 0]);
        $this->actingAs(User::factory()->create(['role' => 'operator']))->postJson('/console/simulate/'.$id)->assertStatus(402);
        $this->assertDatabaseCount('attempts', 0);
        $this->assertDatabaseCount('ledger', 0);
        DB::table('tenants')->update(['balance' => 100]);
        $this->postJson('/console/simulate/'.$id)->assertOk();
        DB::table('attempts')->update(['updated_at' => now()->subMinutes(7)]);
        $this->artisan('schedule:run')->assertSuccessful();
        $this->assertDatabaseHas('messages', ['id' => $id, 'status' => 'unconfirmed']);
        $this->postJson('/console/simulate/'.$id)->assertConflict();
        $this->assertDatabaseCount('ledger', 1);
    }

    public function test_quiet_hours_and_status_api()
    {
        $this->consent();
        $start = now('UTC')->hour;
        $this->postJson('/console/settings', ['timezone' => 'UTC', 'quiet_start' => $start, 'quiet_end' => ($start + 2) % 24])->assertOk();
        $id = $this->approve();
        $this->actingAs(User::factory()->create(['role' => 'owner']))->postJson('/console/simulate/'.$id)->assertConflict();
        $this->assertDatabaseCount('attempts', 0);
        $token = $this->owner->createToken('integration', ['reports', 'campaigns', 'billing'], now()->addHour());
        auth()->forgetGuards();
        $this->withToken($token->plainTextToken)->getJson('/api/v1/messages/'.$id)->assertJsonPath('status', 'queued');
        $this->getJson('/api/v1/balance')->assertJsonPath('balance', 101);
        $this->deleteJson('/api/v1/messages/'.$id)->assertJsonPath('status', 'cancelled');
    }

    public function test_device_journal_acknowledgement_is_scoped_and_replayable()
    {
        $this->consent();
        $id = $this->approve();
        $attempt = app(Simulation::class)->dispatch($id)['attempt_id'];
        $events = DB::table('receipts')->pluck('id')->all();
        $key = Str::random(64);
        DB::table('devices')->update(['credential' => hash('sha256', $key)]);
        $other = Str::random(64);
        DB::table('devices')->insert(['name' => 'other', 'credential' => hash('sha256', $other)]);
        $this->withToken($other)->postJson('/api/gateway/journal', compact('events'))->assertNotFound();
        $data = ['version' => 'test', 'local_pause' => false, 'battery' => 70, 'charging' => false, 'sims' => []];
        foreach ([1, 2] as $_) {
            $this->withToken($key)->postJson('/api/gateway/heartbeat', $data)->assertJsonCount(2, 'simulation_history');
        }
        foreach ([1, 2] as $_) {
            $this->postJson('/api/gateway/journal', compact('events'))->assertJson(['acknowledged' => 2]);
        }
        $this->postJson('/api/gateway/heartbeat', $data)->assertJsonCount(0, 'simulation_history');
        app(Simulation::class)->callback($attempt, MessageState::Sent);
        $this->postJson('/api/gateway/heartbeat', $data)->assertJsonPath('simulation_history.0.state', 'sent');
    }

    private function pilot(): array
    {
        $this->consent();
        $id = $this->approve();
        $device = DB::table('devices')->value('id');
        DB::table('devices')->where('id', $device)->update(['credential' => hash('sha256', 'phone-key')]);
        $auth = ['Authorization' => 'Bearer phone-key'];
        $this->postJson('/api/gateway/pilot/review', compact('id'), $auth)->assertNotFound();
        config(['lala.pilot' => ['tenant' => $this->tenant, 'device' => $device, 'recipients' => ['+251911111111']]]);
        $this->postJson("/console/messages/$id/pilot", ['confirmation' => 'no'])->assertForbidden();
        $this->postJson("/console/messages/$id/pilot", ['confirmation' => 'SEND REAL SMS'])->assertOk();
        $this->postJson('/api/gateway/pilot/review', compact('id'))->assertUnauthorized();
        $job = $this->postJson('/api/gateway/pilot/review', compact('id'), $auth)->assertOk()->json();

        return [$job, $auth];
    }

    public function test_pilot_reviews_and_reconciles_out_of_order_parts()
    {
        [$job,$auth] = $this->pilot();
        $claim = '/api/gateway/pilot/claim';
        $this->postJson($claim, ['body' => 'changed'] + $job, $auth)->assertStatus(409);
        $attempt = $this->postJson($claim, $job, $auth)->assertOk()->json('attempt_id');
        $this->postJson($claim, $job, $auth)->assertNotFound();
        $result = '/api/gateway/pilot/result';
        $event = ['attempt' => $attempt, 'index' => 1, 'sent' => -1];
        $this->postJson($result, $event + ['delivery' => 0], $auth)->assertJson(['status' => 'dispatching']);
        $this->postJson($result, $event, $auth)->assertJson(['status' => 'dispatching']);
        $this->postJson($result, ['sent' => 2] + $event, $auth)->assertStatus(409);
        $this->postJson($result, ['index' => 2] + $event, $auth)->assertNotFound();
        $this->postJson($result, ['index' => 0, 'delivery' => 32] + $event, $auth)->assertJson(['status' => 'sent']);
        $this->postJson($result, ['index' => 0, 'delivery' => 0] + $event, $auth)->assertJson(['status' => 'delivered']);
        $this->assertDatabaseCount('segment_results', 2);
        $this->assertDatabaseCount('ledger', 1);
    }

    public function test_pilot_partial_result_and_timeout()
    {
        [$job,$auth] = $this->pilot();
        $attempt = $this->postJson('/api/gateway/pilot/claim', $job, $auth)->assertOk()->json('attempt_id');
        app(Simulation::class)->callback($attempt, MessageState::Unknown, true);
        $result = '/api/gateway/pilot/result';
        $this->postJson($result, ['attempt' => $attempt, 'index' => 0, 'sent' => 4], $auth)->assertJson(['status' => 'unconfirmed']);
        $this->postJson($result, ['attempt' => $attempt, 'index' => 1, 'sent' => -1], $auth)->assertJson(['status' => 'partial']);
        $this->expectException(HttpException::class);
        app(Simulation::class)->callback($attempt, MessageState::Sent);
    }

    public function test_consent_rechecked_after_phone_review()
    {
        [$job,$auth] = $this->pilot();
        $this->consent(false);
        $this->postJson('/api/gateway/pilot/claim', $job, $auth)->assertStatus(409);
        $this->assertDatabaseCount('attempts', 0);
    }

    public function test_pilot_stop_is_idempotent_and_business_inbox_is_scoped()
    {
        [$job,$auth] = $this->pilot();
        $this->postJson('/api/gateway/pilot/queue', [], $auth)->assertJson(['ids' => [$job['id']],
            'jobs' => [['id' => $job['id'], 'subscription' => $job['subscription'], 'segments' => $job['segments']]],
        ])->assertJsonMissingPath('jobs.0.phone')->assertJsonMissingPath('jobs.0.body');
        $attempt = $this->postJson('/api/gateway/pilot/claim', $job, $auth)->assertOk()->json('attempt_id');
        $reply = ['attempt' => $attempt, 'body' => 'I confirm', 'external_id' => (string) Str::uuid()];
        $this->postJson('/api/gateway/pilot/reply', ['body' => 'OTP 1234'] + $reply, $auth)->assertStatus(422);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/gateway/pilot/reply', $reply, $auth)->assertOk();
        }
        $this->assertDatabaseCount('replies', 1);
        self::assertNotSame('I confirm', DB::table('replies')->value('body'));
        $this->getJson('/console/inbox')->assertJsonPath('data.0.body', 'I confirm');
        $other = DB::table('tenants')->insertGetId(['name' => 'B']);
        $this->actingAs(User::factory()->create(['tenant_id' => $other, 'role' => 'owner']))->getJson('/console/inbox')->assertJsonPath('total', 0);
        $this->actingAs($this->owner);
        $next = $this->approve();
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/gateway/pilot/stop', compact('attempt'), $auth)->assertOk();
        }
        $this->assertDatabaseCount('suppressions', 1);
        $this->assertDatabaseHas('messages', ['id' => $next, 'status' => 'suppressed']);
    }

    public function test_retry_only_creates_one_new_draft_after_all_parts_confirm_no_service()
    {
        [$job,$auth] = $this->pilot();
        $attempt = $this->postJson('/api/gateway/pilot/claim', $job, $auth)->assertOk()->json('attempt_id');
        foreach ([0, 1] as $index) {
            $this->postJson('/api/gateway/pilot/result', compact('attempt', 'index') + ['sent' => 4], $auth)->assertOk();
        }
        $url = '/console/messages/'.$job['id'].'/retry';
        $this->postJson($url)->assertStatus(409);
        $this->travel(6)->minutes();
        $this->postJson($url)->assertOk();
        $this->postJson($url)->assertStatus(409);
        $this->assertDatabaseCount('attempts', 1);
        $this->assertDatabaseHas('messages', ['status' => 'draft', 'pilot' => false]);
    }

    public function test_pilot_authorization_expires_and_other_devices_cannot_view_or_claim()
    {
        [$job,$auth] = $this->pilot();
        DB::table('devices')->insert(['name' => 'other', 'credential' => hash('sha256', 'device-two')]);
        $other = ['Authorization' => 'Bearer device-two'];
        foreach (['claim', 'review'] as $action) {
            $this->postJson('/api/gateway/pilot/'.$action, $job, $other)->assertNotFound();
        }
        $this->travel(25)->hours();
        $this->postJson('/api/gateway/pilot/claim', $job, $auth)->assertNotFound();
        $this->assertDatabaseCount('attempts', 0);
    }
}
