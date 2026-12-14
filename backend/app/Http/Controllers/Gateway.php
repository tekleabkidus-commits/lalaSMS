<?php

namespace App\Http\Controllers;

use App\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Gateway
{
    public function create(Request $r)
    {
        $name = $r->validate(['name' => 'required|string|max:100', 'tenant_id' => 'missing'])['name'];
        $code = Str::random(32);
        $id = DB::table('devices')->insertGetId(['tenant_id' => $r->user()->tenant_id, 'name' => $name, 'activation' => hash('sha256', $code), 'expires_at' => now()->addMinutes(10)]);
        Access::audit('device.created', $id);

        return response()->json(compact('id', 'code'))->header('Cache-Control', 'no-store');
    }

    public static function enabledDevices()
    {
        return DB::table('devices')->where('revoked', false)->where(fn ($q) => $q
            ->whereNull('tenant_id')->orWhereIn('tenant_id', DB::table('tenants')->select('id')->where('active', true)));
    }

    public function enroll(Request $r)
    {
        $code = $r->validate(['code' => 'required|string|size:32'])['code'];

        return DB::transaction(function () use ($code) {
            $device = self::enabledDevices()->where('activation', hash('sha256', $code))->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_unless($device, 401);
            $key = Str::random(64);
            DB::table('devices')->where('id', $device->id)->update(['activation' => null, 'credential' => hash('sha256', $key)]);
            Access::audit('device.enrolled', $device->id, $device->tenant_id);

            return ['credential' => $key, 'name' => $device->name, 'live_sms' => false];
        });
    }

    public function heartbeat(Request $r)
    {
        return DB::transaction(function () use ($r) {
            $device = self::enabledDevices()->where('credential', hash('sha256', $r->bearerToken() ?? ''))->lockForUpdate()->first();
            abort_unless($device, 401);
            $events = DB::table('receipts')->join('attempts', 'attempts.id', '=', 'receipts.attempt_id')
                ->join('sims', 'sims.id', '=', 'attempts.sim_id')->where('sims.device_id', $device->id)->where('attempts.pilot', false);
            if ($r->is('api/gateway/journal')) {
                $ids = $r->validate(['events' => 'required|array|max:100', 'events.*' => 'integer|min:1|distinct'])['events'];
                $mine = $events->whereIn('receipts.id', $ids)->pluck('receipts.id');
                abort_unless($mine->count() === count($ids), 404);
                DB::table('receipts')->whereIn('id', $mine)->whereNull('journaled_at')->update(['journaled_at' => now()]);

                return ['acknowledged' => $mine->count()];
            }
            $q = DB::table('devices')->where('id', $device->id);
            if ($r->is('api/gateway/rotate')) {
                $key = Str::random(64);
                $q->update(['credential' => hash('sha256', $key)]);
                Access::audit('device.rotated', $device->id, $device->tenant_id);

                return ['credential' => $key];
            }
            $d = $r->validate(['version' => 'required|string|max:60', 'battery' => 'required|integer|between:0,100', 'charging' => 'required|boolean', 'temperature' => 'nullable|numeric|between:-50,150', 'local_pause' => 'required|boolean', 'sims' => 'present|array|max:8', 'sims.*' => 'array:slot,subscription,operator', 'sims.*.slot' => 'required|integer|between:0,7', 'sims.*.subscription' => 'required|integer|min:0|distinct', 'sims.*.operator' => 'required|string|max:80']);
            $sims = $d['sims'];
            unset($d['sims']);
            $health = json_encode($d);
            $q->update(['last_seen' => now(), 'health' => $health]);
            DB::table('heartbeats')->insert(['device_id' => $device->id, 'health' => $health]);
            $inventory = DB::table('sims')->where('device_id', $device->id);
            $inventory->whereNotIn('subscription', array_column($sims, 'subscription'))->update(['available' => false, 'approved' => false]);
            foreach ($sims as $sim) {
                $identity = ['device_id' => $device->id, 'subscription' => $sim['subscription']];
                $prior = DB::table('sims')->where($identity)->first();
                if ($prior && ($prior->operator !== $sim['operator'] || $prior->slot != (int) $sim['slot'])) {
                    $sim['approved'] = false;
                }
                DB::table('sims')->updateOrInsert($identity, $sim + ['last_seen' => now(), 'available' => true]);
            }

            // Only simulation metadata for this enrolled device. No recipient data or send jobs.
            $attempts = $events->whereNull('receipts.journaled_at')->orderBy('receipts.id')->limit(100)
                ->get(['receipts.id as event_id', 'receipts.attempt_id as id', 'receipts.state', 'sims.subscription']);

            return ['paused' => $device->paused, 'live_sms' => false, 'name' => $device->name, 'simulation_history' => $attempts, 'release' => DB::table('releases')->latest('id')->first()];
        });
    }

    public function control(Request $r, int $id)
    {
        $action = $r->validate(['action' => 'required|in:pause,resume,revoke'])['action'];
        $tenant = $r->user()->tenant_id;
        $device = DB::table('devices')->where('id', $id)->where('revoked', false)
            ->when($tenant !== null, fn ($q) => $q->where('tenant_id', $tenant));
        $owner = $device->value('tenant_id');
        abort_unless($device->update($action === 'revoke' ? ['revoked' => true, 'credential' => null, 'activation' => null, 'paused' => true] : ['paused' => $action === 'pause']), 404);
        Access::audit('device.'.$action, $id, $owner);

        return ['ok' => true];
    }

    public function policy(Request $r, int $id)
    {
        abort_unless($r->user()->role === 'owner', 403);
        $d = $r->validate(['pool' => 'nullable|string|max:80', 'phone' => 'required|regex:/^\+[1-9][0-9]{7,14}$/', 'per_minute' => 'required|integer|between:0,100000', 'evidence' => 'required|string|max:255', 'shared' => 'required|boolean']);

        return DB::transaction(function () use ($d, $id) {
            $sim = DB::table('sims')->lockForUpdate()->find($id);
            abort_unless($sim, 404);
            $device = DB::table('devices')->find($sim->device_id);
            $tenant = $device->tenant_id;
            abort_if($tenant !== null && ($d['shared'] || ! empty($d['pool'])), 422, 'A tenant device has dedicated SIMs.');
            abort_if($d['per_minute'] > 0 && ($device->revoked || ! $sim->available), 409, 'Sync an active SIM before approval.');
            $count = DB::table('assignments')->where('sim_id', $id)->where('active', true)->count();
            abort_if((! $d['shared'] && $count > 1) || ($count && $sim->phone !== $d['phone']), 409);
            DB::table('sims')->where('id', $id)->update($d + ['approved' => $d['per_minute'] > 0]);
            if ($tenant !== null && $d['per_minute'] > 0 && ! $count) {
                DB::table('assignments')->insert(['sim_id' => $id, 'tenant_id' => $tenant]);
                Access::audit('sim.assigned', $id, $tenant);
            }
            Access::audit('sim.policy', $id, $tenant);

            return ['ok' => true];
        });
    }

    public function assign(Request $r)
    {
        $d = $r->validate(['sim_id' => 'required|integer', 'tenant_id' => 'required|integer|exists:tenants,id', 'active' => 'required|boolean']);

        return DB::transaction(function () use ($d) {
            $sim = DB::table('sims')->lockForUpdate()->find($d['sim_id']);
            abort_unless($sim, 404);
            $device = DB::table('devices')->find($sim->device_id);
            abort_if($device->tenant_id !== null && $device->tenant_id !== (int) $d['tenant_id'], 409, 'This device belongs to another tenant.');
            abort_if($d['active'] && $device->revoked, 409);
            $existing = DB::table('assignments')->where('sim_id', $sim->id)->where('active', true);
            if ($d['active']) {
                abort_if(! $sim->approved || (! $sim->shared && $existing->exists()) || $existing->where('tenant_id', $d['tenant_id'])->exists(), 409);
                DB::table('assignments')->insert($d);
            } else {
                $existing->where('tenant_id', $d['tenant_id'])->update(['active' => false]);
            }
            Access::audit($d['active'] ? 'sim.assigned' : 'sim.removed', $sim->id, $d['tenant_id']);

            return ['ok' => true];
        });
    }
}
