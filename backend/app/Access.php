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

    public function handle($request, $next, string $ability)
    {
        $u = $request->user();
        abort_unless($u && $u->active, 403);
        abort_unless($u->tenant_id === null || DB::table('tenants')->where(['id' => $u->tenant_id, 'active' => true])->exists(), 403, 'This account is suspended.');
        abort_unless($ability === 'any' || in_array($ability, self::abilities($u), true), 403, 'You do not have access to this.');

        return $next($request);
    }

    public static function audit(string $action, $id = null, ?int $tenant = null): void
    {
        DB::table('audit')->insert(['actor' => auth()->id(), 'tenant_id' => $tenant ?? auth()->user()?->tenant_id, 'action' => $action, 'subject' => $id]);
    }
}
