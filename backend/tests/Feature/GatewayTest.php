<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GatewayTest extends TestCase
{
    use RefreshDatabase;

    public function test_enroll_rotate_revoke_and_dedicated_sim()
    {
        $platform = User::factory()->create(['role' => 'owner']);
        $this->actingAs($platform)->postJson('/console/devices', ['name' => 'test'])->assertForbidden();
        $a = DB::table('tenants')->insertGetId(['name' => 'A']);
        $b = DB::table('tenants')->insertGetId(['name' => 'B']);
        $admin = User::factory()->create(['role' => 'administrator', 'tenant_id' => $a]);
        $other = User::factory()->create(['role' => 'owner', 'tenant_id' => $b]);
        $this->actingAs($admin)->postJson('/console/devices', ['name' => 'test', 'tenant_id' => $b])->assertUnprocessable();
        $device = $this->postJson('/console/devices', ['name' => 'test'])->assertOk()->json();
        $this->assertDatabaseHas('devices', ['id' => $device['id'], 'tenant_id' => $a]);
        $this->getJson('/console/devices')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.activation');
        $this->getJson('/console/releases')->assertForbidden();
        $this->getJson('/console/assignments')->assertForbidden();
        $token = $this->postJson('/api/gateway/enroll', $device)->assertOk()->json('credential');
        $this->postJson('/api/gateway/enroll', $device)->assertUnauthorized();
        $data = ['version' => '0.1', 'local_pause' => false, 'battery' => 80, 'charging' => true, 'sims' => [['slot' => 0, 'subscription' => 5, 'operator' => 'Ethio telecom']]];
        $this->withToken($token)->postJson('/api/gateway/heartbeat', $data)->assertJson(['live_sms' => false, 'paused' => true]);
        $new = $this->postJson('/api/gateway/rotate')->assertOk()->json('credential');
        $this->postJson('/api/gateway/heartbeat', $data)->assertUnauthorized();
        $sim = DB::table('sims')->value('id');
        $policy = ['phone' => '+251911111111', 'shared' => false, 'per_minute' => 1, 'evidence' => 'simulation'];
        $this->getJson('/console/sims')->assertOk()->assertJsonPath('data.0.id', $sim);
        $this->postJson('/console/sims/'.$sim, $policy)->assertForbidden();
        $this->actingAs($other)->getJson('/console/devices')->assertJsonCount(0, 'data');
        $this->getJson('/console/sims')->assertJsonCount(0, 'data');
        foreach (['resume', 'pause', 'revoke'] as $action) {
            $this->postJson('/console/devices/'.$device['id'], compact('action'))->assertNotFound();
        }
        $this->actingAs($platform)->getJson('/console/sims')->assertJsonPath('data.0.tenant_id', $a);
        $this->postJson('/console/sims/'.$sim, ['shared' => true] + $policy)->assertUnprocessable();
        $this->postJson('/console/sims/'.$sim, $policy)->assertOk();
        $this->postJson('/console/sims/'.$sim, $policy)->assertOk();
        $this->assertDatabaseCount('assignments', 1);
        $this->assertDatabaseHas('assignments', ['tenant_id' => $a, 'sim_id' => $sim, 'active' => true]);
        $this->postJson('/console/assignments', ['sim_id' => $sim, 'tenant_id' => $b, 'active' => true])->assertConflict();
        $this->actingAs($other)->getJson('/console/senders')->assertJsonCount(0, 'data');
        $this->actingAs($admin)->getJson('/console/senders')->assertJsonPath('data.0.phone', $policy['phone']);
        $this->postJson('/console/devices/'.$device['id'], ['action' => 'resume'])->assertOk();
        $this->withToken($new)->postJson('/api/gateway/heartbeat', $data)->assertOk()->assertJsonPath('paused', false);
        DB::table('tenants')->where('id', $a)->update(['active' => false]);
        $this->postJson('/api/gateway/heartbeat', $data)->assertUnauthorized();
        DB::table('tenants')->where('id', $a)->update(['active' => true]);
        $this->postJson('/console/devices/'.$device['id'], ['action' => 'revoke'])->assertOk();
        $this->postJson('/api/gateway/heartbeat', $data)->assertUnauthorized();
    }

    public function test_legacy_devices_stay_platform_managed_and_cannot_be_claimed_by_assignment(): void
    {
        $t = DB::table('tenants')->insertGetId(['name' => 'Legacy']);
        $id = DB::table('devices')->insertGetId(['name' => 'Shared phone']);
        $sim = DB::table('sims')->insertGetId(['device_id' => $id, 'operator' => 'Test', 'slot' => 0, 'subscription' => 1, 'approved' => true]);
        $this->actingAs(User::factory()->create(['role' => 'owner']))->postJson('/console/assignments', ['tenant_id' => $t, 'sim_id' => $sim, 'active' => true])->assertOk();
        $this->actingAs(User::factory()->create(['tenant_id' => $t, 'role' => 'owner']))->getJson('/console/senders')->assertJsonCount(1, 'data');
        $this->getJson('/console/devices')->assertJsonCount(0, 'data');
        $this->postJson('/console/devices/'.$id, ['action' => 'revoke'])->assertNotFound();
        $this->actingAs(User::factory()->create(['tenant_id' => $t, 'role' => 'campaign_manager']))->postJson('/console/devices', ['name' => 'Phone'])->assertForbidden();
    }
}
