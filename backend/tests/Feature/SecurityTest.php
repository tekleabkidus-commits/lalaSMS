<?php

namespace Tests\Feature;

use App\Jobs\Deliver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_totp_enrollment_and_replay_protection()
    {
        $user = User::factory()->create(['role' => 'owner']);
        $this->actingAs($user);
        $secret = $this->postJson('/console/security', ['password' => 'password'])->assertOk()->json('credential');
        $otp = (new Google2FA)->getCurrentOtp($secret);
        $this->postJson('/console/security', ['password' => 'password', 'otp' => $otp])->assertOk();
        $this->postJson('/logout')->assertOk();
        $d = ['email' => $user->email, 'password' => 'password'];
        $this->postJson('/login', $d)->assertUnauthorized();
        $this->postJson('/login', $d + ['otp' => $otp])->assertUnauthorized();
        $this->assertNotSame($secret, $user->fresh()->mfa_secret);
    }

    public function test_hook_allowlist_signatures_and_duplicate_worker()
    {
        Http::preventStrayRequests();
        $t = DB::table('tenants')->insertGetId(['name' => 'A']);
        $this->actingAs(User::factory()->create(['role' => 'owner', 'tenant_id' => $t]));
        $url = 'https://example.com/callback';
        $this->postJson('/console/hooks', compact('url'))->assertUnprocessable();
        config(['lala.destinations' => [$t => [$url]]]);
        $secret = $this->postJson('/console/hooks', compact('url'))->assertOk()->json('credential');
        $device = DB::table('devices')->insertGetId(['name' => 'Test']);
        $sim = DB::table('sims')->insertGetId(['device_id' => $device, 'subscription' => 1, 'slot' => 0, 'operator' => 'Test']);
        $assignment = DB::table('assignments')->insertGetId(['tenant_id' => $t, 'sim_id' => $sim]);
        $contact = DB::table('contacts')->insertGetId(['tenant_id' => $t, 'phone' => '+251911111111', 'name' => 'Test']);
        $campaign = DB::table('campaigns')->insertGetId(['tenant_id' => $t, 'assignment_id' => $assignment, 'name' => 'Test', 'body' => 'a', 'scheduled_at' => now(), 'request_key' => 'key', 'fingerprint' => 'abc']);
        $id = DB::table('messages')->insertGetId(['tenant_id' => $t, 'campaign_id' => $campaign, 'contact_id' => $contact, 'body' => 'a', 'encoding' => 'GSM-7', 'segments' => 1, 'status' => 'delivered']);
        $m = DB::table('messages')->find($id);
        Deliver::record($m);
        Deliver::record($m);
        Http::fake([$url => Http::response('', 204)]);
        $job = new Deliver(DB::table('deliveries')->sole()->id);
        $job->handle();
        $job->handle();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->hasHeader('X-Lala-Signature', hash_hmac('sha256', $r->header('X-Lala-Time')[0].'.'.$r->body(), $secret)));
    }
}
