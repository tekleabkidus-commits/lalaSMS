<?php

namespace Tests\Feature;

use App\Http\Controllers\Register;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\FakePhone;
use Tests\TestCase;

class OwnerTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'owner', 'tenant_id' => null, 'email' => 'boss@example.com']);
    }

    /** Registers a company and leaves the visitor signed out. */
    private function company(string $name): int
    {
        Register::set('OPEN SESAME');
        $this->postJson('/register', ['name' => $name, 'email' => Str::slug($name).'@example.com', 'password' => 'a good password', 'code' => 'OPEN SESAME'])->assertOk();
        $this->postJson('/logout')->assertOk();

        return DB::table('tenants')->where('name', $name)->value('id');
    }

    private function boss(): static
    {
        $this->flushSession();

        return $this->actingAs($this->owner->fresh());
    }

    public function test_a_company_registers_itself_only_with_the_registration_password(): void
    {
        $d = ['name' => 'Selam Shop', 'email' => 'Selam@Example.com', 'password' => 'a good password'];
        $this->postJson('/register', $d + ['code' => 'anything'])->assertForbidden();
        $this->boss()->postJson('/console/registration', ['password' => 'OPEN SESAME'])->assertOk();
        $this->getJson('/console/registration')->assertJson(['password' => 'OPEN SESAME']);
        $this->postJson('/logout');
        $this->postJson('/register', $d)->assertUnprocessable();
        $this->postJson('/register', $d + ['code' => 'open'])->assertUnprocessable()->assertJson(['message' => 'The registration password is not correct.']);
        $this->postJson('/register', ['email' => 'boss@example.com'] + $d + ['code' => 'wrong'])->assertJson(['message' => 'The registration password is not correct.']);
        $this->assertSame(0, DB::table('tenants')->count());
        $this->postJson('/register', $d + ['code' => ' OPEN SESAME '])->assertOk();
        $me = $this->getJson('/console/me')->assertOk()->json();
        $this->assertSame(['Selam Shop', 'selam@example.com', ['view', 'send', 'manage'], false], [$me['account'], $me['email'], $me['abilities'], $me['visiting']]);
        $this->getJson('/console/phone-login')->assertOk()->assertJsonStructure(['username', 'password']);
        foreach (['/console/registration', '/console/tenants', '/console/owner/reports', '/console/owner/messages', '/console/owner/problems'] as $url) {
            $this->getJson($url)->assertForbidden();
        }
        $this->postJson('/logout');
        $this->postJson('/register', $d + ['code' => 'OPEN SESAME'])->assertUnprocessable();
        $this->postJson('/login', ['email' => 'selam@example.com', 'password' => 'a good password'])->assertOk();
        $this->postJson('/logout');
        $this->boss()->postJson('/console/registration', ['password' => null])->assertOk();
        $this->postJson('/logout');
        $this->postJson('/register', ['name' => 'B', 'email' => 'b@example.com', 'password' => 'a good password', 'code' => 'OPEN SESAME'])->assertForbidden();
    }

    public function test_the_owner_opens_a_tenant_without_its_password_and_comes_back(): void
    {
        [$a, $b] = [$this->company('A'), $this->company('B')];
        $this->boss()->postJson("/console/tenants/$a/open")->assertOk();
        $me = $this->getJson('/console/me')->json();
        $this->assertSame(['A', true], [$me['account'], $me['visiting']]);
        $this->postJson('/console/saved', ['body' => 'Hi'])->assertOk();
        $this->postJson('/console/quiet', ['on' => false])->assertOk();
        $this->assertSame([$this->owner->id], DB::table('audit')->whereIn('action', ['tenant.opened', 'quiet_hours.changed'])->distinct()->pluck('actor')->all(), 'Recorded under the owner');
        $this->postJson("/console/tenants/$b/open")->assertForbidden();
        // The tenant's password stays theirs.
        $this->postJson('/console/password', ['current' => 'password', 'password' => 'something else'])->assertUnprocessable();
        DB::table('tenants')->where('id', $a)->update(['active' => false]);
        $this->getJson('/console/home')->assertOk();
        $this->postJson('/console/leave')->assertOk();
        $this->assertSame(['tenants'], $this->getJson('/console/me')->json('abilities'));
        $this->postJson('/console/leave')->assertForbidden();
        // A removed owner is out everywhere.
        $this->postJson("/console/tenants/$b/open")->assertOk();
        User::whereKey($this->owner->id)->update(['active' => false]);
        $this->getJson('/console/home')->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_a_tenant_cannot_pose_as_the_owner_or_look_at_another_tenant(): void
    {
        [$a, $b] = [$this->company('A'), $this->company('B')];
        $group = DB::table('groups')->insertGetId(['tenant_id' => $b, 'name' => 'VIP']);
        $this->postJson('/login', ['email' => 'a@example.com', 'password' => 'a good password'])->assertOk();
        $this->postJson('/console/leave')->assertForbidden();
        $this->postJson("/console/tenants/$b/open")->assertForbidden();
        $this->getJson("/console/groups/$group?tenant=$b")->assertNotFound();
        $this->getJson("/console/groups/$group/export?tenant=$b")->assertNotFound();
        $this->getJson("/console/reports?group=$group")->assertNotFound();
        $this->assertSame([], $this->getJson("/console/groups?tenant=$b")->assertOk()->json('groups'));
    }

    public function test_the_owner_uploads_and_downloads_contact_groups_of_a_tenant(): void
    {
        [$a, $b] = [$this->company('A'), $this->company('B')];
        $this->boss()->getJson('/console/groups')->assertForbidden();
        $this->getJson('/console/groups?tenant=999')->assertNotFound();
        $file = UploadedFile::fake()->createWithContent('list.csv', "number\n0911000001\n0911000002\n0711000003\n");
        $id = $this->post("/console/groups?tenant=$a", ['name' => 'VIP players', 'file' => $file], ['Accept' => 'application/json'])->assertOk()->json('id');
        $this->assertSame($a, DB::table('groups')->where('id', $id)->value('tenant_id'));
        $this->postJson("/console/groups/$id?tenant=$a", ['action' => 'add', 'numbers' => '0911000004'])->assertOk();
        $this->getJson("/console/groups/$id?tenant=$b")->assertNotFound();
        $r = $this->get("/console/groups/$id/export?tenant=$a")->assertOk();
        $this->assertSame("number\n251711000003\n251911000001\n251911000002\n251911000004\n", $r->streamedContent());
        $this->assertStringContainsString('vip-players.csv', $r->headers->get('content-disposition'));
        // Looking is allowed, sending in their name is not.
        $this->postJson("/console/sends?tenant=$a", [])->assertForbidden();
        $this->getJson("/console/phone-login?tenant=$a")->assertForbidden();
    }

    public function test_reports_by_tenant_group_and_date_and_problems(): void
    {
        [$a, $b] = [$this->company('A'), $this->company('B')];
        foreach ([[$a, 'a'], [$b, 'b']] as [$t, $name]) {
            $this->flushSession();
            $this->actingAs(User::where('tenant_id', $t)->first());
            $login = $this->getJson('/console/phone-login')->json();
            $phone = new FakePhone($this, $name, [1 => 'ethio']);
            $phone->connect($login['username'], $login['password'])->assertOk();
            $phone->behaviour[1] = fn ($job) => $job['to'] === '+251911000002' ? ['state' => 'unknown'] : ['state' => 'sent', 'code' => -1];
            $phone->sync()->assertOk();
            $sim = DB::table('sims')->join('devices', 'devices.id', 'device_id')->where('tenant_id', $t)->value('sims.id');
            $vip = $this->postJson('/console/groups', ['name' => 'VIP', 'numbers' => '0911000001 0911000002'])->json('id');
            $all = $this->postJson('/console/groups', ['name' => 'All', 'numbers' => '0911000001 0911000002 0911000003'])->json('id');
            $send = $this->postJson('/console/sends', ['body' => "From $name", 'groups' => [$vip, $all], 'numbers' => '0911000003 0911000009', 'sims' => [$sim], 'key' => (string) Str::uuid()])->assertOk()->json('id');
            $this->postJson('/console/saved', ['body' => "Saved by $name"])->assertOk();
            for ($i = 0; $i < 6; $i++) {
                $phone->sync()->assertOk();
                $phone->work();
            }
            $phone->sync();
        }
        $own = $this->getJson('/console/reports')->assertOk()->json();
        $this->assertSame([4, 3, 1], [$own['totals']['total'], $own['totals']['sent'], $own['totals']['unconfirmed']]);
        $this->assertSame(['All' => 3, 'VIP' => 2], array_column($own['groups'], 'total', 'name'));
        $this->assertSame(['From b'], array_column($own['sends']['data'], 'body'), 'Only its own sends');
        $one = $this->getJson("/console/reports?group=$vip")->json();
        $this->assertSame([2, 1, 1], [$one['totals']['total'], $one['totals']['sent'], $one['totals']['unconfirmed']]);
        $this->assertSame([2, 1], [$one['sends']['data'][0]['total'], $one['sends']['data'][0]['sent']]);

        $this->boss();
        $every = $this->getJson('/console/owner/reports')->assertOk()->json();
        $this->assertSame(8, $every['totals']['total']);
        $this->assertSame(['A' => 4, 'B' => 4], collect($every['tenants'])->pluck('total', 'name')->sortKeys()->all());
        $this->assertSame(['B', 'A'], array_column($every['sends']['data'], 'tenant'));
        $this->assertSame(4, $this->getJson("/console/owner/reports?tenant=$a")->json('totals.total'));
        $this->assertSame(2, $this->getJson("/console/owner/reports?tenant=$b&group=$vip")->json('totals.total'));
        $this->getJson("/console/owner/reports?tenant=$a&group=$vip")->assertNotFound();
        $today = now('Africa/Addis_Ababa')->toDateString();
        $this->assertSame(8, $this->getJson("/console/owner/reports?from=$today&to=$today")->json('totals.total'));
        $this->assertSame(0, $this->getJson('/console/owner/reports?to=2020-01-01')->json('totals.total'));
        $this->getJson("/console/sends/$send?tenant=$b")->assertOk()->assertJsonPath('send.body', 'From b');
        $this->getJson("/console/sends/$send/numbers?tenant=$b")->assertOk()->assertJsonPath('total', 4);
        $this->getJson("/console/sends/$send?tenant=$a")->assertNotFound();
        $this->assertSame(['Saved by b', 'Saved by a'], array_column($this->getJson('/console/owner/messages')->json('data'), 'body'));
        $this->assertSame(['Saved by a'], array_column($this->getJson("/console/owner/messages?tenant=$a")->json('data'), 'body'));

        $this->travel(5)->minutes();
        $problems = $this->getJson("/console/owner/problems?tenant=$a")->assertOk()->json('problems');
        $this->assertContains('Phone a is offline', array_column($problems, 'text'));
        $this->assertTrue(collect($problems)->contains(fn ($p) => str_starts_with($p['text'], '1 SMS not sent')));
        $this->company('C');
        $this->boss();
        $this->assertTrue(collect($this->getJson('/console/owner/problems')->json('problems'))->contains(fn ($p) => $p['tenant'] === 'C' && $p['text'] === 'No phone connected'));
    }
}
