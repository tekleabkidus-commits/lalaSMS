<?php

namespace App\Http\Controllers;

use App\Access;
use App\Phones\Login;
use App\Sending\Engine;
use App\Sending\Numbers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Phones and SIMs in the back office. */
class Phones
{
    /** Every connected phone with its SIMs, ready ones first. */
    public static function list(int $tenant): array
    {
        $sims = DB::table('devices as d')->leftJoin('sims as s', 's.device_id', 'd.id')->where(['d.tenant_id' => $tenant, 'd.revoked' => false])
            ->select('d.id as device', 'd.name', 'd.model', 'd.last_seen', 'd.paused', 'd.health', 's.id', 's.slot', 's.operator', 's.network', 's.phone',
                's.available', 's.enabled', 's.ready', 's.signal', 's.rate', 's.max_rate', 's.resting_until', 's.problem')
            ->orderBy('d.name')->orderBy('d.id')->orderBy('s.slot')->get();
        $sent = DB::table('texts')->whereIn('sim_id', $sims->pluck('id')->filter())->where('status', 'sent')->where('updated_at', '>=', self::today($tenant))
            ->selectRaw('sim_id, count(*) as today, count(*) filter(where updated_at >= ?) as minute', [now()->subMinute()])->groupBy('sim_id')->get()->keyBy('sim_id');

        return $sims->groupBy('device')->map(function ($rows) use ($sent) {
            $d = $rows[0];
            $health = json_decode($d->health ?? '{}', true);

            return [
                'id' => $d->device, 'name' => $d->name, 'model' => $d->model, 'last_seen' => $d->last_seen, 'paused' => (bool) $d->paused,
                'battery' => $health['battery'] ?? null, 'charging' => $health['charging'] ?? null, 'default_app' => $health['default_app'] ?? null,
                'online' => $d->last_seen !== null && now()->subSeconds(Engine::OFFLINE_AFTER)->lt($d->last_seen),
                // A SIM that was taken out long ago is only noise.
                'sims' => $rows->filter(fn ($s) => $s->id && $s->available)->values()->map(function ($s) use ($sent) {
                    [$state, $note] = Engine::state($s);

                    return ['id' => $s->id, 'slot' => $s->slot + 1, 'operator' => $s->operator, 'network' => $s->network, 'phone' => $s->phone,
                        'enabled' => (bool) $s->enabled, 'signal' => $s->signal, 'rate' => $s->rate, 'max_rate' => $s->max_rate, 'state' => $state, 'note' => $note,
                        'today' => (int) ($sent[$s->id]->today ?? 0), 'minute' => (int) ($sent[$s->id]->minute ?? 0)];
                })->all(),
            ];
        })->values()->all();
    }

    public static function today(int $tenant)
    {
        return now(DB::table('tenants')->where('id', $tenant)->value('timezone'))->startOfDay()->utc();
    }

    public function index(Request $r)
    {
        return ['phones' => self::list($r->user()->tenant_id)];
    }

    public function login(Request $r)
    {
        $t = DB::table('tenants')->find($r->user()->tenant_id);

        return response()->json(['username' => $t->phone_username, 'password' => decrypt($t->phone_password), 'server' => $r->getSchemeAndHttpHost()])
            ->header('Cache-Control', 'no-store');
    }

    /** New password for phones connected from now on. Connected phones keep working. */
    public function renew(Request $r)
    {
        DB::table('tenants')->where('id', $r->user()->tenant_id)->update(['phone_password' => encrypt(Login::password())]);
        Access::audit('phone_login.renewed');

        return $this->login($r);
    }

    public function change(Request $r, int $id)
    {
        $d = $r->validate(['action' => 'required|in:pause,resume,rename,disconnect', 'name' => 'required_if:action,rename|string|max:60']);
        $done = DB::table('devices')->where(['id' => $id, 'tenant_id' => $r->user()->tenant_id, 'revoked' => false])->update(match ($d['action']) {
            'pause' => ['paused' => true],
            'resume' => ['paused' => false],
            'rename' => ['name' => $d['name']],
            'disconnect' => ['revoked' => true, 'credential' => null],
        });
        abort_unless($done, 404);
        Access::audit('phone.'.$d['action'], $id);

        return ['ok' => true];
    }

    public function sim(Request $r, int $id)
    {
        $d = $r->validate(['enabled' => 'sometimes|boolean', 'max_rate' => 'sometimes|integer|between:6,200', 'phone' => 'sometimes|nullable|string|max:30', 'retry' => 'sometimes|accepted']);
        if (! empty($d['phone'])) {
            $d['phone'] = Numbers::normalize($d['phone']) ?? abort(422, 'This phone number is not valid.');
        }
        if (isset($d['max_rate'])) {
            $d['rate'] = DB::raw('least(rate,'.(int) $d['max_rate'].')');
        }
        if (isset($d['retry'])) {
            unset($d['retry']);
            $d += ['resting_until' => null, 'rests' => 0, 'streak' => 0, 'problem' => null];
        }
        abort_unless($d, 422);
        abort_unless(DB::table('sims')->where('id', $id)->whereIn('device_id', DB::table('devices')->select('id')->where('tenant_id', $r->user()->tenant_id))->update($d), 404);
        Access::audit('sim.changed', $id);

        return ['ok' => true];
    }
}
