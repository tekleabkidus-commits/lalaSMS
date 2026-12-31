<?php

namespace App\Http\Controllers;

use App\Access;
use App\Phones\Login;
use App\Sending\Engine;
use App\Sending\Numbers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What the Android app talks to. */
class PhoneApi
{
    public function connect(Request $r)
    {
        $d = $r->validate(['username' => 'required|string|max:60', 'password' => 'required|string|max:100',
            'install' => 'required|string|min:16|max:128', 'model' => 'required|string|max:100']);
        $tenant = DB::table('tenants')->where(['phone_username' => strtolower(trim($d['username'])), 'active' => true])->first();
        // Do the same work for an unknown username, so the answer reveals nothing.
        $real = Login::tidy($tenant ? decrypt($tenant->phone_password) : Login::password());
        abort_unless(hash_equals($real, Login::tidy($d['password'])) && $tenant, 401, 'Wrong username or password.');
        $install = hash('sha256', $d['install']);

        return DB::transaction(function () use ($tenant, $install, $d) {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', [$install]);
            abort_if(DB::table('devices')->where(['install' => $install, 'revoked' => false])->where('tenant_id', '!=', $tenant->id)->exists(),
                409, 'This phone is already connected to another account. Disconnect it there first.');
            $key = Str::random(64);
            $fields = ['credential' => hash('sha256', $key), 'model' => $d['model'], 'revoked' => false, 'connected_at' => now()];
            $known = DB::table('devices')->where(['install' => $install, 'tenant_id' => $tenant->id])->orderByDesc('id')->first();
            if ($known) {
                DB::table('devices')->where('id', $known->id)->update($fields + ($known->revoked ? ['paused' => false] : []));
            }
            $id = $known->id ?? DB::table('devices')->insertGetId($fields + ['tenant_id' => $tenant->id, 'install' => $install, 'name' => $d['model'], 'paused' => false]);
            Access::audit('phone.connected', $id, $tenant->id);

            return ['token' => $key, 'account' => $tenant->name];
        });
    }

    private function device(Request $r): object
    {
        $device = DB::table('devices as d')->join('tenants as t', 't.id', 'd.tenant_id')
            ->where(['d.credential' => hash('sha256', $r->bearerToken() ?? ''), 'd.revoked' => false, 't.active' => true])
            ->select('d.*', 't.name as account')->first();
        abort_unless($device, 401, 'This phone is not connected.');

        return $device;
    }

    public function sync(Request $r, Engine $engine)
    {
        $device = $this->device($r);
        $d = $r->validate([
            'version' => 'required|string|max:40', 'battery' => 'required|integer|between:0,100', 'charging' => 'required|boolean',
            'local_pause' => 'required|boolean', 'default_app' => 'required|boolean', 'problem' => 'nullable|string|max:100',
            'sims' => 'present|array|max:8', 'sims.*.sub' => 'required|integer|min:0|distinct', 'sims.*.slot' => 'required|integer|between:0,7',
            'sims.*.operator' => 'required|string|max:80', 'sims.*.mccmnc' => 'nullable|string|max:8', 'sims.*.phone' => 'nullable|string|max:30',
            'sims.*.ready' => 'required|boolean', 'sims.*.signal' => 'nullable|integer|between:0,4',
            'results' => 'sometimes|array|max:200', 'results.*.id' => 'required|integer|min:1', 'results.*.lease' => 'required|uuid',
            'results.*.state' => 'required|in:sent,failed,partial,unknown', 'results.*.code' => 'nullable|integer|between:-1,100000', 'results.*.modem' => 'nullable|integer|between:-2147483648,2147483647',
            'released' => 'sometimes|array|max:500', 'released.*.id' => 'required|integer|min:1', 'released.*.lease' => 'required|uuid',
        ]);
        $this->health($device, $d);

        return response()->json($engine->sync($device, $d) + ['name' => $device->name, 'account' => $device->account,
            'paused' => (bool) $device->paused, 'latest' => $this->latest()])->header('Cache-Control', 'no-store');
    }

    /** The number of the newest phone app, written next to the app file by the release job. */
    private function latest(): int
    {
        return (int) (json_decode((string) @file_get_contents(public_path('lalasms.json')))->code ?? 0);
    }

    private function health(object $device, array $d): void
    {
        DB::transaction(function () use ($device, $d) {
            DB::table('devices')->where('id', $device->id)->update(['last_seen' => now(), 'health' => json_encode([
                'version' => $d['version'], 'battery' => $d['battery'], 'charging' => $d['charging'], 'local_pause' => $d['local_pause'],
                'default_app' => $d['default_app'], 'problem' => $d['problem'] ?? null])]);
            DB::table('sims')->where('device_id', $device->id)->whereNotIn('subscription', array_column($d['sims'], 'sub'))->update(['available' => false]);
            foreach ($d['sims'] as $sim) {
                $network = match (substr($sim['mccmnc'] ?? '', 0, 5)) {
                    '63601' => 'ethio', '63602' => 'safaricom',
                    default => match (true) {
                        (bool) preg_match('/safari/i', $sim['operator']) => 'safaricom',
                        (bool) preg_match('/ethio/i', $sim['operator']) => 'ethio',
                        default => 'other',
                    },
                };
                $phone = Numbers::normalize($sim['phone'] ?? '');
                DB::table('sims')->upsert([['device_id' => $device->id, 'subscription' => $sim['sub'], 'slot' => $sim['slot'], 'operator' => $sim['operator'],
                    'network' => $network, 'available' => true, 'ready' => $sim['ready'], 'signal' => $sim['signal'] ?? null, 'last_seen' => now(), 'phone' => $phone]],
                    ['device_id', 'subscription'], ['slot', 'operator', 'network', 'available', 'ready', 'signal', 'last_seen'] + ($phone ? [7 => 'phone'] : []));
            }
        });
    }

    /** Someone texted STOP to one of the SIMs. */
    public function stop(Request $r, Engine $engine)
    {
        $device = $this->device($r);
        $phone = Numbers::normalize($r->validate(['phone' => 'required|string|max:30'])['phone']);
        // Only for people this account has texted.
        if ($phone && DB::table('texts')->where(['tenant_id' => $device->tenant_id, 'phone' => $phone])->exists()) {
            $engine->block($device->tenant_id, [$phone], 'Replied STOP');
        }

        return ['ok' => true];
    }

    public function disconnect(Request $r)
    {
        $device = $this->device($r);
        DB::table('devices')->where('id', $device->id)->update(['revoked' => true, 'credential' => null]);
        Access::audit('phone.disconnected', $device->id, $device->tenant_id);

        return ['ok' => true];
    }
}
