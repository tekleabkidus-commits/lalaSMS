<?php

namespace App;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

final class Access
{
    const PLATFORM = [
        'owner' => ['overview', 'staff', 'tenants', 'devices', 'billing', 'audit', 'reports', 'simulate'],
        'super_admin' => ['overview', 'staff', 'tenants', 'devices', 'billing', 'audit', 'reports', 'simulate'],
        'administrator' => ['overview', 'tenants', 'devices', 'reports'],
        'operator' => ['overview', 'devices', 'simulate'],
        'finance' => ['overview', 'billing'],
        'support' => ['overview', 'reports'],
        'auditor' => ['overview', 'audit', 'reports']];

    const TENANT = [
        'owner' => ['overview', 'staff', 'devices', 'contacts', 'campaigns', 'approve', 'billing', 'audit', 'reports', 'tokens'],
        'administrator' => ['overview', 'staff', 'devices', 'contacts', 'campaigns', 'approve', 'billing', 'audit', 'reports', 'tokens'],
        'campaign_manager' => ['overview', 'contacts', 'campaigns', 'reports'],
        'finance' => ['overview', 'billing'],
        'support' => ['overview', 'reports'],
        'analyst' => ['overview', 'reports']];

    public static function roles(?int $tenant): array
    {
        $roles = $tenant === null ? self::PLATFORM : self::TENANT;
        foreach (DB::table('roles')->where('tenant_id', $tenant)->get() as $r) {
            $roles[$r->name] = json_decode($r->abilities, true);
        }

        return $roles;
    }

    public static function abilities(User $u): array
    {
        return self::roles($u->tenant_id)[$u->role] ?? [];
    }

    public function handle($request, $next, string $area, string $permission = 'overview')
    {
        $u = $request->user();
        abort_unless($u && $u->active, 403);
        if ($area !== 'both') {
            abort_unless(($area === 'platform') === ($u->tenant_id === null), 403);
        }
        if ($u->tenant_id !== null) {
            abort_unless(DB::table('tenants')->where('id', $u->tenant_id)->where('active', true)->exists(), 403);
        }
        $abilities = self::abilities($u);
        if ($permission === 'view_campaigns') {
            $permission = $u->tenant_id && in_array('campaigns', $abilities, true) ? 'campaigns' : 'reports';
        }
        abort_unless(in_array($permission, $abilities, true), 403);
        if ($u->currentAccessToken() instanceof PersonalAccessToken) {
            abort_unless($u->tokenCan($permission), 403);
        }

        return $next($request);
    }

    public static function audit(string $action, $id = null, ?int $tenant = null): void
    {
        DB::table('audit')->insert(['actor' => auth()->id(), 'tenant_id' => $tenant ?? auth()->user()?->tenant_id, 'action' => $action, 'subject' => $id]);
    }
}
