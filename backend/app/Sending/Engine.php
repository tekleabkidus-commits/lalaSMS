<?php

namespace App\Sending;

use App\Access;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Shares the waiting texts of each send between the tenant's healthy SIMs.
 *
 * Phones ask for work in small batches. A phone that stops answering simply stops
 * getting work, so everything it has not picked up goes to the other phones.
 * A text a phone picked up but never reported on is marked "unconfirmed" and is not
 * sent again by itself, because the person may already have received it.
 */
final class Engine
{
    /** The first attempt plus three automatic resends. */
    public const MAX_TRIES = 4;

    /** Seconds without contact before a phone counts as offline. */
    public const OFFLINE_AFTER = 60;

    /** A phone must start a text within this many seconds of receiving it. */
    public const START_WITHIN = 60;

    /** After this many seconds without a result, the text is unconfirmed. Longer than START_WITHIN plus the phone's own wait. */
    public const HOLD = 180;

    private const MIN_RATE = 6;

    private const FAILURES_BEFORE_REST = 5;

    /** SIMs that can send right now. Expects the query to use "sims as s" joined to "devices as d". */
    public static function usable(Builder $q): Builder
    {
        return $q->where(['s.available' => true, 's.enabled' => true, 's.ready' => true, 'd.revoked' => false, 'd.paused' => false])
            ->where(fn ($q) => $q->whereNull('s.resting_until')->orWhere('s.resting_until', '<=', now()))
            ->where('d.last_seen', '>', now()->subSeconds(self::OFFLINE_AFTER))
            ->whereRaw("coalesce((d.health->>'local_pause')::boolean,true)=false")
            ->whereRaw("d.health->>'problem' is null");
    }

    /** The same rules as usable(), as a word the back office can show. */
    public static function state(object $s): array
    {
        $health = is_string($s->health) ? json_decode($s->health, true) : (array) $s->health;
        $seen = $s->last_seen ? now()->diffInSeconds($s->last_seen, true) : null;

        return match (true) {
            $seen === null => ['new', 'Waiting for the phone'],
            $seen >= self::OFFLINE_AFTER => ['offline', 'Phone is offline'],
            (bool) $s->paused => ['paused', 'Paused'],
            (bool) ($health['local_pause'] ?? true) => ['paused', 'Paused on the phone'],
            ! empty($health['problem']) => ['problem', $health['problem']],
            ! $s->available => ['problem', 'SIM removed'],
            ! $s->enabled => ['off', 'Turned off'],
            ! $s->ready => ['problem', $s->problem ?: 'No mobile signal'],
            $s->resting_until && now()->lt($s->resting_until) => ['resting', $s->problem ?: 'Resting after failures'],
            default => ['ready', $s->problem ? 'Trying again. Last problem: '.$s->problem : 'Ready'],
        };
    }

    public static function quiet(object $tenant): bool
    {
        [$from, $to] = [$tenant->quiet_start, $tenant->quiet_end];
        if ($from === null || $to === null || $from === $to) {
            return false;
        }
        $hour = now($tenant->timezone)->hour;

        return $from < $to ? $hour >= $from && $hour < $to : $hour >= $from || $hour < $to;
    }

    /** One round with a phone: take its results, then hand it more work. */
    public function sync(object $device, array $input): array
    {
        return DB::transaction(function () use ($device, $input) {
            $tenant = DB::table('tenants')->find($device->tenant_id);
            $this->results($device, $input['results'] ?? []);
            $this->release($device, $input['released'] ?? []);
            $this->tidy($tenant->id);
            $jobs = self::quiet($tenant) ? [] : $this->hand($device);
            $open = DB::table('sends')->where(['tenant_id' => $tenant->id, 'status' => 'sending'])->where('starts_at', '<=', now()->addSeconds(15))->exists();
            $sims = DB::table('sims')->where(['device_id' => $device->id, 'available' => true])->get();

            return [
                'jobs' => array_map(fn ($j) => ['id' => $j->id, 'send' => $j->send_id, 'to' => $j->phone, 'sub' => $j->subscription, 'lease' => $j->lease], $jobs),
                'bodies' => (object) DB::table('sends')->whereIn('id', array_unique(array_column($jobs, 'send_id')))->pluck('body', 'id')->all(),
                'sims' => $sims->map(fn ($s) => ['sub' => $s->subscription, 'rate' => $s->rate,
                    'stop' => ! $s->enabled || ($s->resting_until && now()->lt($s->resting_until))])->all(),
                'start_within' => self::START_WITHIN,
                'wait' => $open ? 3 : 15,
            ];
        }, 3);
    }

    private function results(object $device, array $results): void
    {
        if (! $results) {
            return;
        }
        $texts = DB::table('texts')->whereIn('id', array_column($results, 'id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $sims = DB::table('sims')->where('device_id', $device->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $open = DB::table('sends')->whereIn('id', $texts->pluck('send_id')->unique())->pluck('status', 'id');
        foreach ($results as $r) {
            $text = $texts->get($r['id']);
            // Ignore repeats, and late news about a text that has since moved on.
            if (! $text || $text->lease !== $r['lease'] || ! in_array($text->status, ['sending', 'unconfirmed'], true) || ! $sims->has($text->sim_id)) {
                continue;
            }
            $sim = $sims[$text->sim_id];
            $change = match ($r['state']) {
                'sent' => $this->worked($sim),
                'partial' => ['status' => 'unconfirmed', 'error' => 'Only part of the message was sent'],
                'unknown' => ['status' => 'unconfirmed', 'error' => 'No answer from the network'],
                default => $this->failed($text, $sim, (int) ($r['code'] ?? 1), $r['modem'] ?? null, $open[$text->send_id]),
            };
            DB::table('texts')->where('id', $text->id)->update($change + ['error' => null, 'lease_ends' => null, 'updated_at' => now()]);
            $text->status = $change['status'];
        }
        foreach ($sims as $sim) {
            DB::table('sims')->where('id', $sim->id)->update(['rate' => $sim->rate, 'streak' => $sim->streak, 'rests' => $sim->rests,
                'resting_until' => $sim->resting_until, 'problem' => $sim->problem]);
        }
    }

    private function worked(object $sim): array
    {
        $sim->streak = max(0, $sim->streak) + 1;
        $sim->problem = null;
        $sim->resting_until = null;
        if ($sim->streak % 10 === 0) {
            $sim->rests = 0;
            $sim->rate = max(min($sim->rate, $sim->max_rate), min($sim->max_rate, $sim->rate + 3));
        }

        return ['status' => 'sent'];
    }

    private function failed(object $text, object $sim, int $code, ?int $modem, string $send): array
    {
        $kind = Outcome::of($code);
        $reason = Outcome::reason($code, $modem);
        if ($kind === Outcome::Permanent) {
            return ['status' => 'failed', 'error' => $reason, 'tries' => $text->tries + 1];
        }
        $sim->streak = min(0, $sim->streak) - 1;
        $tries = $text->tries;
        if ($kind === Outcome::SimProblem) {
            $this->rest($sim, $reason);
        } else {
            $sim->rate = max(self::MIN_RATE, min($sim->max_rate, intdiv($sim->rate * 7, 10)));
            if ($kind === Outcome::TooFast || $sim->streak <= -self::FAILURES_BEFORE_REST) {
                $this->rest($sim, $reason);
            }
            if ($kind === Outcome::Retry) {
                $tries++;
            }
        }
        if ($tries >= self::MAX_TRIES) {
            return ['status' => 'failed', 'error' => $reason, 'tries' => $tries];
        }

        return ['status' => $send === 'cancelled' ? 'cancelled' : 'queued', 'error' => $reason, 'tries' => $tries,
            'next_try' => now()->addSeconds($kind === Outcome::Retry ? 5 * $tries : 0)];
    }

    /** Give the SIM a break. Each break in a row is twice as long, up to 30 minutes. */
    private function rest(object $sim, string $why): void
    {
        $sim->problem = $why;
        if ($sim->resting_until && now()->lt($sim->resting_until)) {
            return; // Several failures from the same moment count as one break.
        }
        $sim->resting_until = now()->addMinutes(min(30, 2 ** min(5, $sim->rests)))->toDateTimeString();
        $sim->rests = min(20, $sim->rests + 1);
    }

    /** Texts a phone handed back without starting them. */
    private function release(object $device, array $released): void
    {
        foreach (collect($released)->groupBy('lease') as $lease => $rows) {
            DB::table('texts')->whereIn('id', $rows->pluck('id'))->where(['lease' => $lease])->whereIn('status', ['sending', 'unconfirmed'])
                ->whereIn('sim_id', DB::table('sims')->select('id')->where('device_id', $device->id))
                ->update(['status' => DB::raw("case when (select status from sends where id=texts.send_id)='cancelled' then 'cancelled' else 'queued' end"),
                    'lease' => null, 'lease_ends' => null, 'sim_id' => null, 'error' => null, 'updated_at' => now()]);
        }
    }

    /** Close overdue texts and finished sends. Runs on every phone contact and page view, so no scheduler is needed. */
    public function tidy(int $tenant): void
    {
        DB::table('texts')->whereIn('id', DB::table('texts')->select('id')->where(['tenant_id' => $tenant, 'status' => 'sending'])
            ->where('lease_ends', '<', now())->orderBy('id')->lock('for update skip locked'))
            ->update(['status' => 'unconfirmed', 'error' => 'The phone stopped answering', 'lease_ends' => null, 'updated_at' => now()]);
        // One quick look per open send. Asking about all of them at once makes PostgreSQL read every text.
        foreach (DB::table('sends')->where(['tenant_id' => $tenant, 'status' => 'sending'])->pluck('id') as $id) {
            $left = fn (string $status) => DB::table('texts')->where(['send_id' => $id, 'status' => $status])->limit(1)->value('id');
            if (! $left('queued') && ! $left('sending')) {
                DB::table('sends')->where(['id' => $id, 'status' => 'sending'])->update(['status' => 'done', 'finished_at' => now()]);
            }
        }
    }

    private function hand(object $device): array
    {
        $jobs = [];
        $sims = self::usable(DB::table('sims as s')->join('devices as d', 'd.id', 's.device_id')->where('d.id', $device->id))
            ->select('s.*')->orderBy('s.id')->get();
        $sends = $sims->isEmpty() ? collect() : DB::table('sends')->where(['tenant_id' => $device->tenant_id, 'status' => 'sending'])
            ->where('starts_at', '<=', now())->orderBy('starts_at')->orderBy('id')->get(['id', 'segments']);
        foreach ($sims as $sim) {
            // About 30 seconds of work. After a break or repeated failures, one text at a time until the SIM works again.
            $held = (int) DB::table('texts as t')->join('sends as x', 'x.id', 't.send_id')->where(['t.sim_id' => $sim->id, 't.status' => 'sending'])->sum('x.segments');
            $budget = ($sim->resting_until !== null || $sim->streak <= -3 ? 1 : max(2, intdiv($sim->rate + 1, 2))) - $held;
            foreach ($sends as $send) {
                if ($budget <= 0) {
                    break;
                }
                if (! DB::table('send_sims')->where(['send_id' => $send->id, 'sim_id' => $sim->id])->exists()) {
                    continue;
                }
                $taken = $this->take($send, $sim, max(1, intdiv($budget, $send->segments)));
                $budget -= count($taken) * $send->segments;
                array_push($jobs, ...$taken);
            }
        }

        return $jobs;
    }

    private function take(object $send, object $sim, int $limit): array
    {
        $waiting = fn () => DB::table('texts')->where(['send_id' => $send->id, 'status' => 'queued'])->where('next_try', '<=', now())
            ->orderBy('id')->lock('for update skip locked');
        // Numbers on the SIM's own network first, then any other. A text that failed here goes to a different SIM if one can take it.
        $fresh = fn ($q) => $q->where(fn ($q) => $q->whereNull('sim_id')->orWhere('sim_id', '!=', $sim->id));
        $ids = $fresh($waiting()->where('network', $sim->network))->limit($limit)->pluck('id');
        if ($ids->count() < $limit) {
            $ids = $ids->merge($fresh($waiting()->where('network', '!=', $sim->network))->limit($limit - $ids->count())->pluck('id'));
        }
        if ($ids->count() < $limit && ! $this->others($send->id, $sim->id)) {
            $ids = $ids->merge($waiting()->where('sim_id', $sim->id)->limit($limit - $ids->count())->pluck('id'));
        }
        if ($ids->isEmpty()) {
            return [];
        }
        $lease = (string) Str::uuid();
        DB::table('texts')->whereIn('id', $ids)->update(['status' => 'sending', 'sim_id' => $sim->id, 'lease' => $lease,
            'lease_ends' => now()->addSeconds(self::HOLD), 'updated_at' => now()]);

        return DB::table('texts')->whereIn('id', $ids)->orderBy('id')->get(['id', 'send_id', 'phone', 'lease'])
            ->each(fn ($t) => $t->subscription = $sim->subscription)->all();
    }

    private function others(int $send, int $sim): bool
    {
        return self::usable(DB::table('sims as s')->join('devices as d', 'd.id', 's.device_id')
            ->join('send_sims as c', 'c.sim_id', 's.id')->where('c.send_id', $send)->where('s.id', '!=', $sim))->exists();
    }

    /** Create a send. All numbers are stored first, so nothing is lost if anything stops later. */
    public function create(object $tenant, ?int $user, string $body, array $groups, array $numbers, array $sims, ?CarbonInterface $at, string $key): int
    {
        return DB::transaction(function () use ($tenant, $user, $body, $groups, $numbers, $sims, $at, $key) {
            $names = DB::table('groups')->whereIn('id', $groups)->orderBy('name')->pluck('name')->all();
            if ($numbers) {
                $names[] = number_format(count($numbers)).(count($numbers) === 1 ? ' typed number' : ' typed numbers');
            }
            $id = DB::table('sends')->insertGetId(['tenant_id' => $tenant->id, 'user_id' => $user, 'body' => $body,
                'segments' => Text::measure($body)['segments'], 'status' => 'sending', 'audience' => implode(', ', $names),
                'request_key' => $key, 'starts_at' => $at ?? now(), 'created_at' => now()]);
            DB::table('send_sims')->insert(array_map(fn ($sim) => ['send_id' => $id, 'sim_id' => $sim], $sims));
            $now = now()->toDateTimeString();
            if ($groups) {
                DB::table('send_groups')->insert(array_map(fn ($g) => ['send_id' => $id, 'group_id' => $g], $groups));
                DB::table('texts')->insertOrIgnoreUsing(['send_id', 'tenant_id', 'phone', 'network', 'next_try', 'updated_at', 'groups'],
                    DB::table('group_numbers')->whereIn('group_id', $groups)->selectRaw("?::bigint, ?::bigint, phone,
                     case left(phone,5) when '+2519' then 'ethio' when '+2517' then 'safaricom' else 'other' end, ?::timestamptz, ?::timestamptz, array_agg(group_id)",
                        [$id, $tenant->id, $now, $now])->groupBy('phone')->orderBy('phone'));
            }
            foreach (array_chunk($numbers, 5000) as $chunk) {
                DB::table('texts')->insertOrIgnore(array_map(fn ($p) => ['send_id' => $id, 'tenant_id' => $tenant->id, 'phone' => $p,
                    'network' => Numbers::network($p), 'next_try' => $now, 'updated_at' => $now], $chunk));
            }
            $blocked = DB::table('texts')->where('send_id', $id)
                ->whereIn('phone', DB::table('suppressions')->select('phone')->where('tenant_id', $tenant->id))->update(['status' => 'blocked']);
            $total = DB::table('texts')->where('send_id', $id)->count();
            DB::table('sends')->where('id', $id)->update(compact('total', 'blocked'));
            Access::audit('send.created', $id, $tenant->id);

            return $id;
        });
    }

    /** Never text this number again, including in sends that are already running. */
    public function block(int $tenant, array $phones, string $reason): int
    {
        $n = 0;
        foreach (array_chunk($phones, 1000) as $chunk) {
            $n += DB::table('suppressions')->insertOrIgnore(array_map(fn ($p) => ['tenant_id' => $tenant, 'phone' => $p, 'reason' => $reason], $chunk));
            DB::table('texts')->where(['tenant_id' => $tenant, 'status' => 'queued'])->whereIn('phone', $chunk)->update(['status' => 'blocked', 'error' => null, 'updated_at' => now()]);
        }

        return $n;
    }
}
