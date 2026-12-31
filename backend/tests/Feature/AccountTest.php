<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_step_sign_in_and_replay_protection(): void
    {
        $user = User::factory()->create(['role' => 'owner', 'email' => 'owner@example.com']);
        $this->actingAs($user);
        $secret = $this->postJson('/console/security', ['password' => 'password'])->assertOk()->json('credential');
        $otp = (new Google2FA)->getCurrentOtp($secret);
        $this->postJson('/console/security', ['password' => 'password', 'otp' => $otp])->assertOk();
        $this->postJson('/logout')->assertOk();
        $d = ['email' => 'Owner@example.com', 'password' => 'password'];
        $this->postJson('/login', $d)->assertUnauthorized();
        $this->postJson('/login', $d + ['otp' => $otp])->assertUnauthorized();
        DB::table('users')->update(['mfa_secret' => null]);
        $this->postJson('/login', $d)->assertOk();
    }

    public function test_first_owner_and_health(): void
    {
        config(['lala.bootstrap_email' => 'first@example.com', 'lala.bootstrap_password' => 'a long first password']);
        $this->artisan('lala:bootstrap-owner')->assertSuccessful();
        $this->artisan('lala:bootstrap-owner')->assertSuccessful();
        $this->assertSame(1, User::count());
        $this->getJson('/ready')->assertOk()->assertExactJson(['database' => true]);
        $this->artisan('lala:check')->assertSuccessful();
    }

    public function test_existing_groups_and_tenants_are_carried_over(): void
    {
        $this->artisan('migrate:rollback', ['--step' => 2])->assertSuccessful();
        $t = DB::table('tenants')->insertGetId(['name' => 'Old']);
        DB::table('contacts')->insert([['tenant_id' => $t, 'phone' => '+251911000001', 'name' => 'A', 'group_name' => 'VIP'], ['tenant_id' => $t, 'phone' => '+251911000002', 'name' => 'B', 'group_name' => '']]);
        $this->artisan('migrate')->assertSuccessful();
        $this->assertSame(['Earlier contacts', 'VIP'], DB::table('groups')->orderBy('name')->pluck('name')->all());
        $this->assertSame(2, DB::table('group_numbers')->count());
        $this->assertNotNull(DB::table('tenants')->value('phone_username'));
        $this->assertSame(2, DB::table('contacts')->count());
    }

    public function test_browsers_never_keep_an_old_page_or_app(): void
    {
        // A plain index.html would be served by the web server itself, without these headers.
        $this->assertFileDoesNotExist(public_path('index.html'));
        $page = $this->get('/', ['If-Modified-Since' => 'Tue, 01 Jan 1980 00:00:01 GMT'])->assertOk()->assertSee('<div id="root">', false);
        foreach ([$page, $this->get('/app')->assertOk()] as $r) {
            $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        }
        $this->assertNull($page->headers->get('Last-Modified'));
    }
}
