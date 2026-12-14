<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CloudInstallTest extends TestCase
{
    use RefreshDatabase;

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
}
