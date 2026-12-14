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
        $this->actingAs(User::factory()->create(['role' => 'owner']));
        $a = DB::table('tenants')->insertGetId(['name' => 'A']);
        $b = DB::table('tenants')->insertGetId(['name' => 'B']);
        $device = $this->postJson('/console/devices', ['name' => 'test'])->assertOk()->json();
        $token = $this->postJson('/api/gateway/enroll', $device)->assertOk()->json('credential');
        $this->postJson('/api/gateway/enroll', $device)->assertUnauthorized();
        $data = ['version' => '0.1', 'local_pause' => false, 'battery' => 80, 'charging' => true, 'sims' => [['slot' => 0, 'subscription' => 5, 'operator' => 'Ethio telecom']]];
        $this->withToken($token)->postJson('/api/gateway/heartbeat', $data)->assertJson(['live_sms' => false, 'paused' => true]);
        $new = $this->postJson('/api/gateway/rotate')->assertOk()->json('credential');
        $this->postJson('/api/gateway/heartbeat', $data)->assertUnauthorized();
        $sim = DB::table('sims')->value('id');
        $this->postJson('/console/sims/'.$sim, ['phone' => '+251911111111', 'shared' => false, 'per_minute' => 1, 'evidence' => 'simulation'])->assertOk();
        $this->postJson('/console/assignments', ['sim_id' => $sim, 'tenant_id' => $a, 'active' => true])->assertOk();
        $this->postJson('/console/assignments', ['sim_id' => $sim, 'tenant_id' => $b, 'active' => true])->assertConflict();
        $this->withToken($new)->postJson('/api/gateway/heartbeat', $data)->assertOk();
        $this->postJson('/console/devices/'.$device['id'], ['action' => 'revoke'])->assertOk();
        $this->postJson('/api/gateway/heartbeat', $data)->assertUnauthorized();
    }
}
