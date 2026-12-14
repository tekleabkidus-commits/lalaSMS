<?php

namespace App\Domain\Messaging;

use App\Access;
use App\Domain\Messaging\MessageState as State;
use App\Jobs\Deliver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Shared quota reservation. Pilot attempts require a reviewed, device-scoped job. */
final class Simulation
{
    public function dispatch(int $message, ?array $review = null): array
    {
        return DB::transaction(function () use ($message, $review) {
            $initial = DB::table('messages')->find($message);
            abort_unless($initial, 404);
            $t = DB::table('tenants')->lockForUpdate()->find($initial->tenant_id);
            $campaign = DB::table('campaigns')->lockForUpdate()->find($initial->campaign_id);
            $m = DB::table('messages')->lockForUpdate()->find($message);
            abort_unless($t->active && $m->status === 'queued' && in_array($campaign->status, ['active', 'scheduled']) && now()->gte($campaign->scheduled_at), 409, 'Campaign or message unavailable');
            abort_unless($m->pilot === ($review !== null), 409);
            $hour = now($t->timezone)->hour;
            if ($t->quiet_start !== null && $t->quiet_start !== $t->quiet_end) {
                $quiet = $t->quiet_start < $t->quiet_end
                    ? ($hour >= $t->quiet_start && $hour < $t->quiet_end)
                    : ($hour >= $t->quiet_start || $hour < $t->quiet_end);
                abort_if($quiet, 409, 'Tenant quiet hours');
            }
            $contact = DB::table('contacts')->lockForUpdate()->find($m->contact_id);
            $allowed = DB::table('consents')->where('contact_id', $contact->id)->latest('id')->value('granted');
            if (! $allowed || DB::table('suppressions')->where(['tenant_id' => $t->id, 'phone' => $contact->phone])->exists()) {
                $this->move($m, State::Suppressed);
                $this->finish($campaign->id);

                return ['status' => 'suppressed'];
            }
            $a = DB::table('assignments')->lockForUpdate()->find($campaign->assignment_id);
            $sim = DB::table('sims')->lockForUpdate()->find($a->sim_id);
            $device = DB::table('devices')->lockForUpdate()->find($sim->device_id);
            if ($review !== null) {
                abort_unless(now()->subDay()->lt($m->updated_at) && $device->id === $review['device'] && $contact->phone === $review['phone']
                    && $m->body === $review['body'] && $m->segments === $review['segments']
                    && $sim->subscription === $review['subscription'], 409);
            }
            $health = json_decode($device->health ?? '{}');
            abort_unless($a->active && $sim->approved && $sim->available && $sim->last_seen && now()->subMinutes(3)->lt($sim->last_seen) && ! $device->revoked && ! $device->paused && ! ($health->local_pause ?? true) && ($health->battery ?? 0) >= 10 && ($health->temperature ?? 0) < 50, 409, 'Sender unavailable or paused');
            $usage = fn ($field, $id, $from) => DB::table('attempts')->where($field, $id)->where('created_at', '>=', $from)->sum('segments');
            abort_if($usage('sim_id', $sim->id, now()->subMinute()) + $m->segments > $sim->per_minute ||
            $usage('tenant_id', $t->id, today()) + $m->segments > $t->daily_limit ||
            $usage('tenant_id', $t->id, today()->startOfMonth()) + $m->segments > $t->monthly_limit, 429, 'Segment limit reached');
            $free = min($t->free_segments, $m->segments);
            $cost = ($m->segments - $free) * $t->price;
            $balance = $t->balance - $cost;
            abort_if($balance < -$t->credit_limit, 402, 'Insufficient credit');
            DB::table('tenants')->where('id', $t->id)->update(['balance' => $balance, 'free_segments' => $t->free_segments - $free]);
            DB::table('ledger')->insert(['tenant_id' => $t->id, 'amount' => -$cost, 'reason' => $review ? 'Pilot reservation' : 'Simulated submission', 'balance' => $balance, 'segments' => $m->segments, 'request_key' => ($review ? 'pilot:' : 'simulation:').$m->id]);
            $id = (string) Str::uuid();
            DB::table('attempts')->insert(['id' => $id, 'message_id' => $m->id, 'tenant_id' => $t->id, 'sim_id' => $sim->id, 'segments' => $m->segments, 'state' => 'assigned', 'pilot' => $review !== null]);
            $this->move($m, State::Assigned);
            $this->receipt($t->id, $id, 'accepted');
            $this->move($m, State::Dispatching);
            $this->receipt($t->id, $id, 'dispatching');
            DB::table('attempts')->where('id', $id)->update(['state' => 'dispatching']);
            DB::table('campaigns')->where('id', $campaign->id)->update(['status' => 'active']);

            return ['attempt_id' => $id, 'status' => 'dispatching'];
        }, 3);
    }

    private function receipt(int $tenant, string $attempt, string $state): void
    {
        DB::table('receipts')->insert(['tenant_id' => $tenant, 'attempt_id' => $attempt, 'state' => $state]);
    }

    private function move(object $message, State $next): void
    {
        abort_unless(State::from($message->status)->allows($next), 409, 'Invalid transition');
        $message->status = $next->value;
        DB::table('messages')->where('id', $message->id)->update(['status' => $next->value, 'updated_at' => now()]);
        Deliver::record($message);
        Access::audit(($message->pilot ? 'pilot.' : 'simulation.').$next->value, $message->id, $message->tenant_id);
    }

    private function finish(int $campaign): void
    {
        $q = DB::table('messages')->where('campaign_id', $campaign);
        if (! (clone $q)->whereIn('status', ['draft', 'queued', 'assigned', 'dispatching', 'unconfirmed'])->exists()) {
            $ok = $q->whereIn('status', ['sent', 'delivered'])->exists();
            DB::table('campaigns')->where('id', $campaign)->whereIn('status', ['active', 'scheduled', 'paused'])->update(['status' => $ok ? 'completed' : 'failed']);
        }
    }

    public function callback(string $id, State $next, bool $timeout = false, bool $pilot = false): array
    {
        return DB::transaction(function () use ($id, $next, $timeout, $pilot) {
            $attempt = DB::table('attempts')->where('id', $id)->lockForUpdate()->first();
            abort_unless($attempt && ($timeout || $attempt->pilot === $pilot), 404);
            $campaign = DB::table('messages')->where('id', $attempt->message_id)->value('campaign_id');
            DB::table('campaigns')->lockForUpdate()->find($campaign);
            $m = DB::table('messages')->lockForUpdate()->find($attempt->message_id);
            if (($timeout && $m->status !== 'dispatching') || DB::table('receipts')->where(['attempt_id' => $id, 'state' => $next->value])->exists()) {
                return ['status' => $m->status];
            }
            $this->move($m, $next);
            $this->receipt($m->tenant_id, $id, $next->value);
            DB::table('attempts')->where('id', $id)->update(['state' => $next->value, 'updated_at' => now()]);
            $this->finish($campaign);

            return ['status' => $m->status];
        }, 3);
    }
}
