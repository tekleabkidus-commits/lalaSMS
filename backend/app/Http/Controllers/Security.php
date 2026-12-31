<?php

namespace App\Http\Controllers;

use App\Access;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

class Security
{
    public function login(Request $r, Google2FA $totp)
    {
        $credentials = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
        // Phone keyboards like to capitalise the first letter of an email.
        $credentials['email'] = User::whereRaw('lower(email)=?', [strtolower($credentials['email'])])->value('email') ?? $credentials['email'];
        $ok = Auth::attemptWhen($credentials + ['active' => true], function (User $user) use ($r, $totp) {
            if ($user->tenant_id && ! DB::table('tenants')->where('id', $user->tenant_id)->value('active')) {
                return false;
            }
            if (! $user->mfa_secret) {
                return true;
            }
            $code = $r->input('otp');
            if (! is_string($code) || ! preg_match('/^\d{6}$/D', $code)) {
                return false;
            }
            $step = $totp->verifyKeyNewer(decrypt($user->mfa_secret), $code, $user->mfa_step, 1);

            return $step && User::whereKey($user->id)->where('mfa_secret', $user->mfa_secret)->where('mfa_step', '<', $step)->update(['mfa_step' => $step]);
        });
        abort_unless($ok, 401);
        $r->session()->regenerate();
        $r->session()->forget('owner');
        Access::audit('login');

        return ['token' => csrf_token()];
    }

    public function manage(Request $r, Google2FA $totp)
    {
        $u = $r->user();
        $data = $r->validate(['password' => 'required|current_password', 'otp' => 'nullable|digits:6']);
        if (! $u->mfa_secret && empty($data['otp'])) {
            $secret = $totp->generateSecretKey(32);
            $r->session()->put('enrollment', [$u->id, encrypt($secret), time() + 600]);

            return ['credential' => $secret];
        }
        $pending = $r->session()->get('enrollment');
        $enabled = (bool) $u->mfa_secret;
        abort_unless($enabled || ($pending && $pending[0] === $u->id && $pending[2] > time()), 422, 'Request a key first');
        $secret = $u->mfa_secret ?? $pending[1];
        $step = $totp->verifyKeyNewer(decrypt($secret), $data['otp'] ?? '', (int) $u->mfa_step, 1);
        abort_unless($step, 422, 'Invalid or reused code');
        abort_unless(User::whereKey($u->id)->where('mfa_secret', $u->mfa_secret)->where('mfa_step', '<', $step)->update(['mfa_secret' => $enabled ? null : $secret, 'mfa_step' => $enabled ? 0 : $step]), 409);
        $r->session()->forget('enrollment');
        DB::table('sessions')->where('user_id', $u->id)->where('id', '!=', $r->session()->getId())->delete();
        Access::audit($enabled ? 'mfa.disabled' : 'mfa.enabled');

        return ['ok' => true];
    }
}
