<?php

namespace App\Http\Controllers;

use App\Access;
use App\Models\User;
use App\Phones\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** People, account settings, saved messages and, for the platform owner, tenants. */
class Team
{
    public function me(Request $r)
    {
        $u = $r->user();
        $t = $u->tenant_id ? DB::table('tenants')->find($u->tenant_id) : null;

        return ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'account' => $t?->name, 'abilities' => Access::abilities($u), 'mfa' => (bool) $u->mfa_secret,
            'timezone' => $t?->timezone, 'quiet_start' => $t?->quiet_start, 'quiet_end' => $t?->quiet_end];
    }

    public function people(Request $r)
    {
        return ['people' => DB::table('users')->where('tenant_id', $r->user()->tenant_id)->orderBy('id')->get(['id', 'name', 'email', 'role', 'active'])
            ->map(fn ($u) => ['role' => match ($u->role) {
                'owner' => 'owner', 'administrator' => 'administrator', 'sender', 'campaign_manager' => 'sender', default => 'viewer'
            }] + (array) $u)];
    }

    public function invite(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:100', 'email' => 'required|email|max:255|unique:users', 'password' => 'required|string|min:10|max:72', 'role' => 'required|in:administrator,sender,viewer']);
        $u = User::forceCreate(['email' => strtolower($d['email']), 'tenant_id' => $r->user()->tenant_id] + $d);
        Access::audit('person.added', $u->id);

        return ['id' => $u->id];
    }

    public function person(Request $r, int $id)
    {
        $active = $r->validate(['active' => 'required|boolean'])['active'];
        $u = User::where('tenant_id', $r->user()->tenant_id)->findOrFail($id);
        abort_if($u->role === 'owner' || $u->id === $r->user()->id, 403, 'This person cannot be turned off.');
        $u->forceFill(['active' => $active])->save();
        DB::table('sessions')->where('user_id', $id)->delete();
        Access::audit($active ? 'person.enabled' : 'person.disabled', $id);

        return ['ok' => true];
    }

    public function password(Request $r)
    {
        $d = $r->validate(['current' => 'required|current_password', 'password' => 'required|string|min:10|max:72']);
        $r->user()->forceFill(['password' => Hash::make($d['password'])])->save();
        DB::table('sessions')->where('user_id', $r->user()->id)->where('id', '!=', $r->session()->getId())->delete();
        Access::audit('password.changed');

        return ['ok' => true];
    }

    public function quiet(Request $r)
    {
        $d = $r->validate(['on' => 'required|boolean', 'from' => 'required_if:on,true|integer|between:0,23', 'to' => 'required_if:on,true|integer|between:0,23|different:from']);
        DB::table('tenants')->where('id', $r->user()->tenant_id)->update(['quiet_start' => $d['on'] ? $d['from'] : null, 'quiet_end' => $d['on'] ? $d['to'] : null]);
        Access::audit('quiet_hours.changed');

        return ['ok' => true];
    }

    public function saved(Request $r)
    {
        return ['messages' => DB::table('templates')->where('tenant_id', $r->user()->tenant_id)->orderByDesc('id')->limit(100)->get(['id', 'name', 'body'])];
    }

    public function save(Request $r)
    {
        $body = $r->validate(['body' => 'required|string|max:1000'])['body'];

        return ['id' => DB::table('templates')->insertGetId(['tenant_id' => $r->user()->tenant_id, 'name' => mb_substr($body, 0, 60), 'body' => $body])];
    }

    public function forget(Request $r, int $id)
    {
        DB::table('templates')->where(['tenant_id' => $r->user()->tenant_id, 'id' => $id])->delete();

        return ['ok' => true];
    }

    public function tenants()
    {
        return DB::table('tenants as t')->select('id', 'name', 'active', 'created_at')
            ->selectSub(DB::table('users')->select('email')->whereColumn('tenant_id', 't.id')->where('role', 'owner')->orderBy('id')->limit(1), 'email')
            ->selectSub(DB::table('devices')->selectRaw('count(*)')->whereColumn('tenant_id', 't.id')->where('revoked', false), 'phones')
            ->selectSub(DB::table('devices')->selectRaw('count(*)')->whereColumn('tenant_id', 't.id')->where('revoked', false)->where('last_seen', '>', now()->subMinute()), 'online')
            ->selectSub(DB::table('texts')->selectRaw('count(*)')->whereColumn('tenant_id', 't.id')->where('status', 'sent')->where('updated_at', '>=', now()->subDays(30)), 'sent')
            ->orderByDesc('id')->paginate(50);
    }

    public function tenant(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:100|unique:tenants', 'email' => 'required|email|max:255|unique:users', 'password' => 'required|string|min:10|max:72'],
            ['name.unique' => 'A tenant with this name already exists.', 'email.unique' => 'This email already has an account.']);

        return DB::transaction(function () use ($d) {
            $id = DB::table('tenants')->insertGetId(['name' => $d['name']] + Login::fresh($d['name']));
            User::forceCreate(['name' => $d['name'], 'email' => strtolower($d['email']), 'password' => $d['password'], 'tenant_id' => $id, 'role' => 'owner']);
            Access::audit('tenant.created', $id, $id);

            return ['id' => $id];
        });
    }

    public function toggle(Request $r, int $id)
    {
        $active = $r->validate(['active' => 'required|boolean'])['active'];
        abort_unless(DB::table('tenants')->where('id', $id)->update(compact('active')), 404);
        Access::audit($active ? 'tenant.enabled' : 'tenant.suspended', $id, $id);

        return ['ok' => true];
    }
}
