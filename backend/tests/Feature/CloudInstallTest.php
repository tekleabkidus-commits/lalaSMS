<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class CloudInstallTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_stays_throttled_in_postgres_when_the_default_redis_cache_is_down(): void
    {
        config([
            'cache.default' => 'redis',
            'app.maintenance.driver' => 'cache',
            'app.maintenance.store' => 'database',
            'session.driver' => 'database',
            'session.encrypt' => true,
            'lala.pilot' => [],
        ]);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        Redis::shouldReceive('connection')->twice()->andThrow(new \RuntimeException('Connection timed out at private connection details'));
        $owner = User::factory()->create(['role' => 'owner']);
        $credentials = ['email' => $owner->email, 'password' => 'password'];

        $this->getJson('/csrf')->assertOk()->assertJsonStructure(['token']);
        $this->postJson('/login', $credentials)->assertOk();
        $this->assertTrue(DB::table('cache')->where('key', 'like', '%login:%')->exists());
        $this->getJson('/console/me')->assertOk()->assertJsonPath('role', 'owner');
        $this->postJson('/logout')->assertOk();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/login', ['email' => $owner->email, 'password' => 'wrong'])->assertUnauthorized();
        }
        $this->postJson('/login', $credentials)->assertTooManyRequests();
        $this->getJson('/ready')->assertServiceUnavailable()->assertExactJson([
            'database' => true, 'redis' => false, 'live_sms' => false,
        ]);
        $this->artisan('lala:check')
            ->expectsOutputToContain('OK Sessions (database)')
            ->expectsOutputToContain('OK Maintenance off (database)')
            ->expectsOutputToContain('OK Rate limits (database)')
            ->expectsOutputToContain('timed out')
            ->doesntExpectOutputToContain('private connection details')
            ->assertFailed();
    }

    public function test_readiness_and_diagnostics_with_healthy_services(): void
    {
        Redis::shouldReceive('connection->ping')->twice()->andReturn(true);
        config(['lala.pilot' => []]);
        $this->getJson('/ready')->assertOk()->assertExactJson([
            'database' => true, 'redis' => true, 'live_sms' => false,
        ]);
        $this->artisan('lala:check')->expectsOutputToContain('OK Redis')->assertSuccessful();
    }

    public function test_owner_creation_is_noninteractive_and_never_resets_or_adds_another_owner(): void
    {
        $password = bin2hex(random_bytes(18));
        config(['lala.bootstrap_email' => 'First@EXAMPLE.COM', 'lala.bootstrap_password' => $password]);
        $this->artisan('lala:bootstrap-owner --no-interaction')->doesntExpectOutputToContain($password)->assertSuccessful();
        $owner = User::sole();
        $this->assertSame('first@example.com', $owner->email);
        $this->assertSame('owner', $owner->role);
        $this->assertNull($owner->tenant_id);
        $this->assertTrue(Hash::check($password, $owner->password));

        config(['lala.bootstrap_email' => 'another@example.com', 'lala.bootstrap_password' => bin2hex(random_bytes(18))]);
        $this->artisan('lala:bootstrap-owner')->assertSuccessful();
        config(['lala.bootstrap_email' => null, 'lala.bootstrap_password' => null]);
        $this->artisan('lala:bootstrap-owner')->assertSuccessful();
        $this->assertSame($owner->password, User::sole()->password);
        $this->assertSame($owner->email, User::sole()->email);
    }

    public function test_first_owner_requires_valid_inputs_and_cannot_take_over_an_existing_user(): void
    {
        config(['lala.bootstrap_email' => null, 'lala.bootstrap_password' => null]);
        $this->artisan('lala:bootstrap-owner')->assertFailed();
        config(['lala.bootstrap_email' => 'existing@example.com', 'lala.bootstrap_password' => 'short']);
        $this->artisan('lala:bootstrap-owner')->assertFailed();
        $this->assertDatabaseCount('users', 0);

        $existing = User::factory()->create(['email' => 'existing@example.com', 'role' => 'analyst']);
        config(['lala.bootstrap_password' => bin2hex(random_bytes(18))]);
        $this->artisan('lala:bootstrap-owner')->assertFailed();
        $this->assertSame('analyst', User::sole()->role);
        $this->assertSame($existing->password, User::sole()->password);
    }

    public function test_startup_and_csrf_use_encrypted_database_sessions(): void
    {
        config(['session.driver' => 'database', 'session.encrypt' => true]);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->get('/up')->assertOk();
        $token = $this->getJson('/csrf')->assertOk()->json('token');
        $this->assertNotEmpty($token);
        $handler = app('session.store')->getHandler();
        $this->assertInstanceOf(DatabaseSessionHandler::class, $handler);
        $this->assertTrue(method_exists($handler, 'create_sid'));
        $this->assertTrue($handler->validateId(session()->getId()));
        $this->assertStringNotContainsString($token, base64_decode(DB::table('sessions')->where('id', session()->getId())->value('payload')));
    }

    public function test_rotation_preserves_mfa_and_revokes_only_the_matching_owners_access(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'mfa_secret' => encrypt('test')]);
        $other = User::factory()->create(['role' => 'analyst']);
        foreach ([$owner, $other] as $user) {
            $user->createToken('test');
            DB::table('sessions')->insert(['user_id' => $user->id, 'id' => 'test-'.$user->id, 'payload' => 'test', 'last_activity' => time()]);
            DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'test']);
        }
        $password = bin2hex(random_bytes(18));
        config(['lala.bootstrap_email' => $owner->email, 'lala.bootstrap_password' => $password]);
        $cmd = 'lala:bootstrap-owner --rotate-password --no-interaction';
        $this->artisan($cmd)->doesntExpectOutputToContain($password)->assertSuccessful();
        $this->assertTrue(Hash::check($password, $owner->fresh()->password));
        $this->assertSame($owner->mfa_secret, $owner->fresh()->mfa_secret);
        $this->assertSame(0, $owner->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['user_id' => $owner->id]);
        $this->assertDatabaseHas('sessions', ['user_id' => $other->id]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $owner->email]);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $other->email]);
        $owner->refresh();
        $this->artisan($cmd)->assertSuccessful();
        $this->assertSame($owner->password, $owner->fresh()->password);
    }

    public function test_rotation_rejects_unrelated_or_ambiguous_owner_accounts(): void
    {
        $owner = User::factory()->create(['role' => 'owner']);
        $cmd = 'lala:bootstrap-owner --rotate-password --no-interaction';
        config(['lala.bootstrap_email' => 'different@example.com', 'lala.bootstrap_password' => bin2hex(random_bytes(18))]);
        $this->artisan($cmd)->assertFailed();
        config(['lala.bootstrap_email' => $owner->email]);
        $owner->forceFill(['active' => false])->save();
        $this->artisan($cmd)->assertFailed();
        $owner->forceFill(['active' => true])->save();
        User::factory()->create(['role' => 'owner']);
        $this->artisan($cmd)->assertFailed();
        $this->assertSame($owner->password, $owner->fresh()->password);
    }
}
