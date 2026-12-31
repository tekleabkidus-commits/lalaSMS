<?php

namespace App\Http\Controllers;

use App\Sending\Engine;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Totals over many sends. A tenant sees its own. The platform owner sees all tenants, or one. */
class Reports
{
    private const COUNTS = "count(*) as total, count(*) filter(where m.status='sent') as sent, count(*) filter(where m.status='failed') as failed,
        count(*) filter(where m.status='unconfirmed') as unconfirmed, count(*) filter(where m.status in ('queued','sending')) as waiting,
        count(*) filter(where m.status='blocked') as blocked, count(*) filter(where m.status='cancelled') as cancelled";

    public function __invoke(Request $r, Sends $sends, Engine $engine)
    {
        $d = $r->validate(['tenant' => 'nullable|integer', 'group' => 'nullable|integer', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $tenant = $r->user()->tenant_id ?? (isset($d['tenant']) ? (int) $d['tenant'] : null);
        $group = isset($d['group']) ? (int) $d['group'] : null;
        abort_if($group && ! DB::table('groups')->where('id', $group)->when($tenant, fn ($q) => $q->where('tenant_id', $tenant))->exists(), 404, 'This group no longer exists.');
        if ($tenant) {
            $engine->tidy($tenant);
        }
        $zone = ($tenant ? DB::table('tenants')->where('id', $tenant)->value('timezone') : null) ?? 'Africa/Addis_Ababa';
        $day = fn (string $date) => CarbonImmutable::createFromFormat('!Y-m-d', $date, $zone);
        $chosen = fn ($q) => $q
            ->when($tenant, fn ($q) => $q->where('x.tenant_id', $tenant))
            ->when($group, fn ($q) => $q->whereExists(fn ($q) => $q->from('send_groups as sg')->whereColumn('sg.send_id', 'x.id')->where('sg.group_id', $group)))
            ->when($d['from'] ?? null, fn ($q, $v) => $q->where('x.created_at', '>=', $day($v)->utc()))
            ->when($d['to'] ?? null, fn ($q, $v) => $q->where('x.created_at', '<', $day($v)->addDay()->utc()));
        $texts = fn () => $chosen(DB::table('texts as m')->join('sends as x', 'x.id', 'm.send_id'))
            ->when($group, fn ($q) => $q->whereRaw('m.groups @> array[?]::bigint[]', [$group]));

        return ['totals' => $texts()->selectRaw(self::COUNTS)->first(),
            // One line per tenant when looking at all of them, one line per contact group inside a tenant.
            'tenants' => $tenant ? [] : $texts()->join('tenants as t', 't.id', 'x.tenant_id')->groupBy('t.id', 't.name')->selectRaw('t.id,t.name,'.self::COUNTS)->orderByDesc('total')->limit(200)->get(),
            'groups' => ! $tenant || $group ? [] : $texts()->crossJoin(DB::raw('lateral unnest(m.groups) as part(id)'))->join('groups as g', 'g.id', 'part.id')
                ->groupBy('g.id', 'g.name')->selectRaw('g.id,g.name,'.self::COUNTS)->orderByDesc('total')->limit(200)->get(),
            'sends' => $sends->list($chosen, $group)];
    }
}
