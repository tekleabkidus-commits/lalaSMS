<?php

namespace Tests\Feature;

use App\Domain\Messaging\MessageState;
use App\Domain\Messaging\Simulation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LoadTest extends TestCase
{
    use RefreshDatabase;

    public function test_synthetic_batch_and_reconciliation()
    {
        $count = 1000;
        $t = DB::table('tenants')->insertGetId(['name' => 'Synthetic', 'daily_limit' => $count, 'monthly_limit' => $count, 'balance' => 10000, 'price' => 2]);
        $user = User::factory()->create(['role' => 'owner', 'tenant_id' => $t]);
        $this->actingAs($user);
        $device = DB::table('devices')->insertGetId(['name' => 'Simulator', 'paused' => false, 'health' => '{"local_pause":false,"battery":90}']);
        $sim = DB::table('sims')->insertGetId(['device_id' => $device, 'subscription' => 0, 'slot' => 0, 'operator' => 'simulated only', 'approved' => true, 'per_minute' => $count, 'last_seen' => now()]);
        $a = DB::table('assignments')->insertGetId(['tenant_id' => $t, 'sim_id' => $sim]);
        $contacts = [];
        for ($i = 0; $i < $count; $i++) {
            $contacts[] = ['name' => "Test $i", 'tenant_id' => $t, 'phone' => "synthetic-$i", 'group_name' => 'fixture'];
        }
        DB::table('contacts')->insert($contacts);
        DB::statement("insert into consents(tenant_id,contact_id,granted,source) select tenant_id,id,true,'synthetic' from contacts where tenant_id=?", [$t]);
        $start = microtime(true);
        $id = $this->postJson('/console/campaigns', ['name' => 'Load', 'body' => 'ሰላም {{name}}', 'assignment_id' => $a, 'group_name' => 'fixture'], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->json('id');
        $this->postJson("/console/campaigns/$id", ['action' => 'approve'])->assertOk();
        $this->assertDatabaseCount('messages', $count);
        $service = app(Simulation::class);
        $ids = DB::table('messages')->orderBy('id')->limit(100)->pluck('id');
        foreach ($ids as $i => $message) {
            $attempt = $service->dispatch($message)['attempt_id'];
            if ($i % 10 === 0) {
                $service->callback($attempt, MessageState::Unknown);
            }
            $service->callback($attempt, MessageState::Sent);
            $service->callback($attempt, MessageState::Delivered);
            $service->callback($attempt, MessageState::Delivered);
        }
        $this->assertDatabaseCount('ledger', 100);
        $this->assertDatabaseHas('tenants', ['balance' => 9800]);
        self::assertSame(100, DB::table('messages')->where('status', 'delivered')->count());
        self::assertSame(900, DB::table('messages')->where('status', 'queued')->count());
        fwrite(STDERR, sprintf("1000 drafts and 100 simulated submissions with duplicate receipts in %.3fs\n", microtime(true) - $start));
    }
}
