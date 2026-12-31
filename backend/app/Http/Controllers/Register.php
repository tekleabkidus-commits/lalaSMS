<?php

namespace App\Http\Controllers;

use App\Access;
use App\Models\User;
use App\Phones\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** A business makes its own account. It must know the one registration password the platform owner gives out. */
class Register
{
    private const KEY = 'registration_password';

    private static function password(): ?string
    {
        $saved = DB::table('settings')->where('key', self::KEY)->value('value');

        return $saved === null ? null : decrypt($saved);
    }

    public static function set(string $password): void
    {
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => encrypt(trim($password))]);
    }

    public function create(Request $r)
    {
        $code = $r->validate(['code' => 'required|string|max:100'], ['code.required' => 'Type the registration password.'])['code'];
        $right = self::password();
        abort_if($right === null, 403, 'New registrations are closed.');
        // Checked first, so nobody without it can find out which emails or companies exist.
        abort_unless(hash_equals($right, trim($code)), 422, 'The registration password is not correct.');
        $id = self::tenant($r);
        $r->session()->forget('owner');
        Auth::login(User::where('tenant_id', $id)->firstOrFail());
        Access::audit('tenant.registered', $id, $id);

        return ['token' => csrf_token()];
    }

    /** Used here and when the platform owner adds a tenant. */
    public static function tenant(Request $r): int
    {
        $r->merge(['email' => strtolower(trim((string) $r->input('email'))), 'name' => trim((string) $r->input('name'))]);
        $d = $r->validate(['name' => 'required|string|max:100|unique:tenants', 'email' => 'required|email|max:255|unique:users', 'password' => 'required|string|min:10|max:72'],
            ['name.required' => 'Type the company name.', 'name.unique' => 'A company with this name already exists.', 'email.unique' => 'This email already has an account.']);

        return DB::transaction(function () use ($d) {
            $id = DB::table('tenants')->insertGetId(['name' => $d['name']] + Login::fresh($d['name']));
            User::forceCreate(['name' => $d['name'], 'email' => $d['email'], 'password' => $d['password'], 'tenant_id' => $id, 'role' => 'owner']);

            return $id;
        });
    }

    public function show()
    {
        return response()->json(['password' => self::password()])->header('Cache-Control', 'no-store');
    }

    public function change(Request $r)
    {
        $password = $r->validate(['password' => 'nullable|string|min:6|max:100'])['password'] ?? null;
        $password ? self::set($password) : DB::table('settings')->where('key', self::KEY)->delete();
        Access::audit($password ? 'registration.changed' : 'registration.closed');

        return ['ok' => true];
    }
}
