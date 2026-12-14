<?php

namespace App\Http\Controllers;

use App\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class Reports
{
    public function usage(Request $r)
    {
        $filters = $r->validate(['unit' => 'sometimes|in:hour,day,week,month', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'campaign' => 'nullable|integer']);
        $unit = $filters['unit'] ?? 'day';
        $start = $r->date('from') ?? today()->subDays(29);
        $end = ($r->date('to') ?? today())->addDay();
        abort_if($start >= $end || $start->diffInDays($end) > 367, 422, 'Choose up to one year');
        $tenant = $r->user()->tenant_id;

        return DB::table('messages')->when($tenant, fn ($q) => $q->where('tenant_id', $tenant))
            ->when($r->filled('campaign'), fn ($q) => $q->whereIn('campaign_id', DB::table('campaigns')->select('id')->where('series_id', $r->integer('campaign'))))
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->selectRaw("date_trunc('$unit',created_at) as period,tenant_id,count(*) as total,sum(segments) as segments,
 count(*) filter(where status in ('sent','delivered')) as sent_including_delivered,
 count(*) filter(where status='delivered') as delivered,
 count(*) filter(where status='unconfirmed') as unconfirmed,
 count(*) filter(where status='partial') as partial, count(*) filter(where status='delivery_failed') as delivery_failed,
 count(*) filter(where status in ('temporarily_failed','permanently_failed','failed')) as failed,
 count(*) filter(where status='suppressed') as suppressed")
            ->groupBy('period', 'tenant_id')->orderByDesc('period')->orderBy('tenant_id')->paginate(50);
    }

    public function invoices(Request $r)
    {
        $t = $r->user()->tenant_id;

        return DB::table('ledger')->when($t, fn ($q) => $q->where('tenant_id', $t))->where('segments', '>', 0)
            ->selectRaw("tenant_id, to_char(created_at,'YYYY-MM') as month,
 concat('SIM-',tenant_id,'-',to_char(created_at,'YYYY-MM')) as invoice,
 sum(segments) as segments, -sum(amount) as minor_units,
 CASE WHEN max(created_at)<date_trunc('month',now()) THEN 'closed' ELSE 'open' END as status")
            ->groupByRaw("tenant_id,to_char(created_at,'YYYY-MM')")->orderByDesc('month')->orderBy('tenant_id')->paginate(50);
    }

    public function notifications(Request $r)
    {
        $t = $r->user()->tenant_id;
        $q = DB::table('messages')->whereIn('status', ['unconfirmed', 'failed', 'partial', 'delivery_failed', 'permanently_failed', 'temporarily_failed'])->when($t, fn ($q) => $q->where('tenant_id', $t))->selectRaw("id,tenant_id,'Message '||status as alert, updated_at as observed");
        if (in_array('billing', Access::abilities($r->user()))) {
            $q->unionAll(DB::table('tenants')->when($t, fn ($q) => $q->where('id', $t))->whereRaw('balance + credit_limit < price * 10 AND free_segments < 10')->selectRaw("id,id,'Low balance',now()"));
        }
        if (in_array('devices', Access::abilities($r->user()))) {
            $q->unionAll(DB::table('devices')->when($t, fn ($q) => $q->where('tenant_id', $t))->where('revoked', false)->where('last_seen', '<', now()->subMinutes(3))->selectRaw("id,tenant_id,'Device offline',last_seen"));
        }

        return $q->orderByDesc('observed')->paginate(50);
    }

    public function health()
    {
        // Do not expose connection errors or let an unavailable queue mask a healthy database.
        $database = rescue(fn () => (bool) DB::selectOne('select 1 as value')->value, false, report: false);
        $redis = rescue(fn () => (bool) Redis::connection()->ping(), false, report: false);

        return response()->json([
            'database' => $database,
            'redis' => $redis,
            'live_sms' => (bool) config('lala.pilot'),
        ], $database && $redis ? 200 : 503)->header('Cache-Control', 'no-store');
    }
}
