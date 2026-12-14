<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PlatformTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_and_suspension()
    {
        $user = User::factory()->create(['role' => 'auditor']);
        $this->postJson('/login', ['email' => $user->email, 'password' => 'bad'])->assertUnauthorized();
        $this->postJson('/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $this->getJson('/console/me')->assertOk();
        $user->forceFill(['active' => false])->save();
        Auth::forgetGuards();
        $this->getJson('/console/me')->assertForbidden();
    }

    public function test_tenant_staff_and_role_isolation()
    {
        $a = DB::table('tenants')->insertGetId(['name' => 'A']);
        $b = DB::table('tenants')->insertGetId(['name' => 'B']);
        $owner = User::factory()->create(['tenant_id' => $a, 'role' => 'owner']);
        $other = User::factory()->create(['tenant_id' => $b, 'role' => 'support']);
        $this->actingAs($owner)->getJson('/console/staff')->assertJsonCount(1, 'data')->assertJsonMissing(['email' => $other->email]);
        $this->postJson('/console/staff/'.$other->id, ['active' => false])->assertNotFound();
        $this->getJson('/console/tenants')->assertForbidden();
        $this->postJson('/console/roles', ['name' => 'reader', 'abilities' => ['reports']])->assertOk();
        $this->postJson('/console/roles', ['name' => 'bad', 'abilities' => ['tenants']])->assertUnprocessable();
        $this->actingAs($other)->getJson('/console/staff')->assertForbidden();
        $this->getJson('/console/billing')->assertForbidden();
        DB::table('tenants')->where('id', $b)->update(['active' => false]);
        $this->getJson('/console/me')->assertForbidden();
    }

    public function test_adjustment_replay_and_immutable_ledger()
    {
        $this->actingAs(User::factory()->create(['role' => 'owner']));
        $t = $this->postJson('/console/tenants', ['name' => 'A', 'email' => 'a@example.org', 'password' => Str::random(24)])->assertOk()->json('id');
        $d = ['tenant_id' => $t, 'key' => Str::uuid()->toString(), 'reason' => 'deposit', 'amount' => 900];
        foreach ([1, 2] as $_) {
            $this->postJson('/console/adjust', $d)->assertJson(['balance' => 900]);
        }
        $this->assertDatabaseCount('ledger', 1);
        $this->expectException(QueryException::class);
        DB::table('ledger')->delete();
    }

    public function test_navigation_does_not_consume_security_rate_limit()
    {
        $this->actingAs(User::factory()->create(['role' => 'owner']));
        for ($i = 0; $i < 12; $i++) {
            $this->getJson('/console/me')->assertOk();
        }
        for ($i = 0; $i < 10; $i++) {
            $this->getJson('/console/security')->assertOk();
        }
        $this->getJson('/console/security')->assertTooManyRequests();
        $this->getJson('/console/tenants')->assertOk();
    }
}
