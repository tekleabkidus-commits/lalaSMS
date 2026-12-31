<?php

namespace App;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class Access
{
    /**
     * view: see sends and phones. send: also create sends and number groups.
     * manage: also connect phones, change settings and add people.
     */
    public static function abilities(User $u): array
    {
        if ($u->tenant_id === null) {
            return in_array($u->role, ['owner', 'super_admin', 'administrator'], true) ? ['tenants'] : [];
        }

        return match ($u->role) {
            'owner', 'administrator' => ['view', 'send', 'manage'],
            'sender', 'campaign_manager' => ['view', 'send'],
            default => ['view'],
        };
    }

    /** The tenant this request works on: the person's own, or the one the platform owner is looking at. */
    public static function tenant(): int
    {
        return (int) (request()->attributes->get('tenant') ?? auth()->user()?->tenant_id ?? abort(403));
    }

    public function handle($request, $next, string $ability)
    {
        $u = $request->user();
        abort_unless($u && $u->active, 403);
        $owner = $request->session()->get('owner');
        if ($owner && ! User::where(['id' => $owner, 'active' => true])->whereNull('tenant_id')->exists()) {
            auth()->logout();
            $request->session()->invalidate();
            abort(401);
        }
        abort_unless($u->tenant_id === null || $owner || DB::table('tenants')->where(['id' => $u->tenant_id, 'active' => true])->exists(), 403, 'This account is suspended.');
        // The platform owner may look at any tenant and keep its contact groups, by naming the tenant in the address.
        if ($u->tenant_id === null && in_array($ability, ['view', 'lists'], true) && in_array('tenants', self::abilities($u), true) && $request->query('tenant')) {
            $tenant = (int) $request->query('tenant');
            abort_unless(DB::table('tenants')->where('id', $tenant)->exists(), 404, 'This tenant does not exist.');
            $request->attributes->set('tenant', $tenant);

            return $next($request);
        }
        $ability = $ability === 'lists' ? 'send' : $ability;
        abort_unless($ability === 'any' || in_array($ability, self::abilities($u), true), 403, 'You do not have access to this.');

        return $next($request);
    }

    public static function audit(string $action, $id = null, ?int $tenant = null): void
    {
        DB::table('audit')->insert(['actor' => (request()->hasSession() ? request()->session()->get('owner') : null) ?? auth()->id(), 'tenant_id' => $tenant ?? request()->attributes->get('tenant') ?? auth()->user()?->tenant_id, 'action' => $action, 'subject' => $id]);
    }
}
