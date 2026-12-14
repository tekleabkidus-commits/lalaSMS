<?php

namespace App\Http\Controllers;

use App\Access;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class Admin
{
    public function index(Request $r, string $page)
    {
        $u = $r->user();
        $t = $u->tenant_id;
        if ($page === 'me') {
            return ['name' => $u->name, 'role' => $u->role, 'tenant_id' => $t, 'abilities' => Access::abilities($u), 'roles' => in_array('staff', Access::abilities($u)) ? Access::roles($t) : [], 'simulation' => ! config('lala.pilot') || ($t !== null && config('lala.pilot.tenant') !== $t)];
        }
        $scope = fn ($table) => DB::table($table)->when($t !== null, fn ($q) => $q->where('tenant_id', $t));
        if ($page === 'overview') {
            $states = $scope('messages')->selectRaw('status,count(*) as total,sum(segments) as segments')->groupBy('status')->get();

            return ['states' => $states, 'campaigns' => $scope('campaign_series')->count(), 'contacts' => $scope('contacts')->count(), 'online' => ! in_array('devices', Access::abilities($u)) ? null : $scope('devices')->where('revoked', false)->where('last_seen', '>', now()->subMinutes(3))->count(), 'tenants' => $t ? null : DB::table('tenants')->count(), 'daily' => $scope('messages')->where('created_at', '>=', today()->subDays(6))->selectRaw('date(created_at) as day,count(*) as total')->groupByRaw('date(created_at)')->get()];
        }
        $q = match ($page) {
            'tenants' => DB::table('tenants')->select('id', 'name', 'active', 'created_at'),
            'billing' => DB::table('tenants')->when($t, fn ($q) => $q->where('id', $t)),
            'devices' => $scope('devices')->select('id', 'name')
                ->when(! $t, fn ($q) => $q->addSelect('tenant_id')
                    ->selectSub(DB::table('tenants')->select('name')->whereColumn('tenants.id', 'devices.tenant_id'), 'tenant'))
                ->addSelect('last_seen', 'paused', 'revoked')
                ->selectRaw("(health->>'battery') || '%' as battery, (health->>'local_pause')::boolean as phone_paused, health->>'version' as version"),
            'sims' => DB::table('sims as s')->join('devices as d', 'd.id', 's.device_id')
                ->select('s.id as id', 'd.name as device', 's.device_id')
                ->when($t, fn ($q) => $q->where('d.tenant_id', $t),
                    fn ($q) => $q->leftJoin('tenants as t', 't.id', 'd.tenant_id')->addSelect('d.tenant_id', 't.name as tenant'))
                ->addSelect('s.slot', 's.operator', 's.phone', 's.approved', 's.available', 's.per_minute', 's.last_seen', 's.subscription')
                ->when(! $t, fn ($q) => $q->addSelect('s.evidence', 's.shared', 's.pool')),
            'staff' => DB::table('users')->where('tenant_id', $t)->select('id', 'name', 'email', 'role', 'active'),
            'roles' => DB::table('roles')->where('tenant_id', $t),
            'attempts' => $scope('attempts')->select('id', 'message_id', 'state', 'segments', 'pilot', 'updated_at'),
            'messages' => DB::table('messages as m')->join('campaigns as c', 'c.id', 'm.campaign_id')
                ->when($t, fn ($q) => $q->where('m.tenant_id', $t))
                ->when($r->filled('send'), fn ($q) => $q->where('m.campaign_id', $r->integer('send')))
                ->select('m.id as id', 'c.series_id as campaign_id', 'm.campaign_id as send_id', 'm.segments', 'm.encoding', 'm.status', 'm.pilot', 'm.updated_at')
                ->when($r->filled('send') && $t && in_array('contacts', Access::abilities($u)),
                    fn ($q) => $q->join('contacts as p', 'p.id', 'm.contact_id')->addSelect('p.name', 'p.phone')),
            'campaigns' => $scope('campaign_series')->select('id', 'name')
                ->when(! $t, fn ($q) => $q->addSelect('tenant_id'))
                ->selectRaw('(select count(*) from campaigns where series_id=campaign_series.id) as messages')
                ->addSelect('created_at'),
            default => $scope($page)
        };

        return $q->orderByDesc('id')->paginate(50);
    }

    public function tenants(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:100|unique:tenants', 'email' => 'required|email|unique:users', 'password' => 'required|string|min:14|max:72']);

        return DB::transaction(function () use ($d) {
            $id = DB::table('tenants')->insertGetId(['name' => $d['name']]);
            User::forceCreate($d + ['tenant_id' => $id, 'role' => 'owner']);
            Access::audit('tenant.created', $id, $id);

            return ['id' => $id];
        });
    }

    public function roles(Request $r)
    {
        $tenant = $r->user()->tenant_id;
        $roles = Access::roles($tenant);
        $d = $r->validate(['name' => ['required', 'alpha_dash', 'max:50', Rule::notIn(array_keys($roles))], 'abilities' => 'required|array', 'abilities.*' => [Rule::in(Access::abilities($r->user()))]]);
        $id = DB::table('roles')->insertGetId(['tenant_id' => $tenant, 'name' => $d['name'], 'abilities' => json_encode(array_values(array_unique(array_merge(['overview'], $d['abilities']))))]);
        Access::audit('role.created', $id);

        return ['id' => $id];
    }

    public function staff(Request $r)
    {
        $u = $r->user();
        $roles = Access::roles($u->tenant_id);
        $d = $r->validate(['name' => 'required|string|max:100', 'email' => 'required|email|unique:users', 'password' => 'required|string|min:14|max:72', 'role' => ['required', 'string', Rule::in(array_keys($roles))]]);
        abort_if($d['role'] === 'owner' || array_diff($roles[$d['role']], Access::abilities($u)), 403);
        $staff = User::forceCreate($d + ['tenant_id' => $u->tenant_id]);
        Access::audit('staff.created', $staff->id);

        return ['id' => $staff->id];
    }

    public function toggle(Request $r, int $id)
    {
        $active = $r->validate(['active' => 'required|boolean'])['active'];
        $staff = $r->is('console/staff/*');
        $u = $r->user();
        if ($staff) {
            $target = User::where('tenant_id', $u->tenant_id)->findOrFail($id);
            abort_if($target->role === 'owner' || $target->id === $u->id || array_diff(Access::abilities($target), Access::abilities($u)), 403);
            $target->forceFill(['active' => $active])->save();
            $target->tokens()->delete();
            DB::table('sessions')->where('user_id', $id)->delete();
        } else {
            abort_unless(DB::table('tenants')->where('id', $id)->update(compact('active')), 404);
        }
        Access::audit(($staff ? 'staff' : 'tenant').($active ? '.enabled' : '.disabled'), $id, $staff ? $u->tenant_id : $id);

        return ['ok' => true];
    }

    public function pricing(Request $r)
    {
        $d = $r->validate(['tenant_id' => 'required|integer|exists:tenants,id'] + array_fill_keys(['price', 'daily_limit', 'monthly_limit', 'credit_limit', 'free_segments'], 'required|integer|min:0|max:1000000000'));
        $id = $d['tenant_id'];
        unset($d['tenant_id']);
        DB::table('tenants')->where('id', $id)->update($d);
        Access::audit('pricing.changed', $id, $id);

        return ['ok' => true];
    }

    public function adjust(Request $r)
    {
        $d = $r->validate(['tenant_id' => 'required|integer', 'amount' => 'required|integer|between:-1000000000,1000000000', 'reason' => 'required|string|max:200', 'key' => 'required|uuid']);

        return DB::transaction(function () use ($d) {
            $t = DB::table('tenants')->lockForUpdate()->find($d['tenant_id']);
            abort_unless($t, 404);
            $key = 'manual:'.$d['key'];
            $previous = DB::table('ledger')->where(['tenant_id' => $t->id, 'request_key' => $key])->first();
            if ($previous) {
                abort_if($previous->amount != (int) $d['amount'] || $previous->reason !== $d['reason'], 409);

                return ['balance' => $previous->balance];
            }
            $balance = $t->balance + $d['amount'];
            abort_if($balance < -$t->credit_limit, 422);
            DB::table('tenants')->where('id', $t->id)->update(compact('balance'));
            DB::table('ledger')->insert(['tenant_id' => $t->id, 'request_key' => $key, 'amount' => $d['amount'], 'balance' => $balance, 'reason' => $d['reason']]);
            Access::audit('wallet.adjusted', $key, $t->id);

            return compact('balance');
        });
    }
}
