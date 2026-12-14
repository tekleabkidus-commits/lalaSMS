<?php

namespace App\Http\Controllers;

use App\Access;
use App\Domain\Messaging\Text;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Campaigns
{
    private function authorizedSenders(int $tenant)
    {
        return DB::table('assignments as a')->join('sims as s', 'a.sim_id', '=', 's.id')
            ->join('devices as d', 'd.id', 's.device_id')
            ->where(['a.tenant_id' => $tenant, 'a.active' => true, 's.approved' => true, 'd.revoked' => false])
            ->where(fn ($q) => $q->whereNull('d.tenant_id')->orWhere('d.tenant_id', $tenant));
    }

    public function senders(Request $r)
    {
        return $this->authorizedSenders($r->user()->tenant_id)
            ->select('a.id', 's.phone', 's.operator', 's.shared', 's.available')->orderBy('a.id')->paginate(50);
    }

    public function create(Request $r)
    {
        // Keep complete submissions from older consoles working across a rolling deployment.
        if ($r->hasAny(['assignment_id', 'body', 'phones', 'group_name', 'scheduled_at'])) {
            return $this->submit($r);
        }
        $name = $r->validate(['name' => 'required|string|max:100'])['name'];
        $key = $r->header('Idempotency-Key');
        abort_if($key !== null && ! Str::isUuid($key), 422, 'Provide a UUID Idempotency-Key');
        $tenant = $r->user()->tenant_id;

        return DB::transaction(function () use ($tenant, $name, $key) {
            DB::table('tenants')->lockForUpdate()->find($tenant);
            if ($key !== null) {
                $existing = DB::table('campaign_series')->where(['tenant_id' => $tenant, 'request_key' => $key])->first();
                if ($existing) {
                    abort_if($existing->name !== $name, 409, 'This request already created a different campaign.');

                    return ['id' => $existing->id, 'name' => $name];
                }
            }
            $id = DB::table('campaign_series')->insertGetId(['tenant_id' => $tenant, 'name' => $name, 'request_key' => $key]);
            Access::audit('campaign.created', $id);

            return compact('id', 'name');
        });
    }

    public function sends(Request $r, int $series)
    {
        $tenant = $r->user()->tenant_id;
        $campaign = DB::table('campaign_series')->when($tenant, fn ($q) => $q->where('tenant_id', $tenant))->find($series);
        abort_unless($campaign, 404);
        $query = DB::table('campaigns as c')->where(['c.tenant_id' => $campaign->tenant_id, 'c.series_id' => $series])
            ->select('c.id', 'c.scheduled_at', 'c.status', 'c.created_at')
            ->selectRaw('(select count(*) from messages where campaign_id=c.id) as recipients,
                (select count(*) from messages where campaign_id=c.id and status=\'suppressed\') as suppressed');
        if ($tenant && in_array('campaigns', Access::abilities($r->user()), true)) {
            $query->join('assignments as a', 'a.id', 'c.assignment_id')->join('sims as s', 's.id', 'a.sim_id')
                ->addSelect('c.body', 'c.group_name', 's.phone as sender');
        }

        return response()->json($query->orderByDesc('c.id')->paginate(25))->header('Cache-Control', 'no-store');
    }

    public function preview(Request $r)
    {
        $body = $r->validate(['body' => 'required|string|max:1600'])['body'];

        return Text::measure($body);
    }

    public function submit(Request $r, ?int $series = null)
    {
        $d = $r->validate([
            'name' => $series === null ? 'required|string|max:100' : 'missing',
            'assignment_id' => 'required|integer',
            'body' => 'required|string|max:1600',
            'scheduled_at' => 'nullable|date',
            'phones' => 'required_without:group_name|prohibits:group_name|array|min:1|max:5000',
            'phones.*' => 'required|string|max:30',
            'group_name' => 'required_without:phones|nullable|string|max:100',
        ]);
        $t = $r->user()->tenant_id;
        if ($series !== null) {
            $parent = DB::table('campaign_series')->where('tenant_id', $t)->find($series);
            abort_unless($parent, 404);
            $d['series_id'] = $series;
            $d['name'] = $parent->name;
        }
        $key = $r->header('Idempotency-Key');
        abort_unless(is_string($key) && Str::isUuid($key), 422, 'Provide a UUID Idempotency-Key');
        $fingerprint = hash('sha256', json_encode($d));

        return DB::transaction(function () use ($t, $d, $key, $fingerprint) {
            DB::table('tenants')->lockForUpdate()->find($t);
            $existing = DB::table('campaigns')->where(['tenant_id' => $t, 'request_key' => $key])->first();
            if ($existing) {
                abort_if($existing->fingerprint !== $fingerprint, 409);

                return ['id' => $existing->id];
            }
            abort_unless($this->authorizedSenders($t)->where('a.id', $d['assignment_id'])->exists(), 422, 'No authorized sender');
            $q = DB::table('contacts')->where('tenant_id', $t);
            if (! empty($d['phones'])) {
                $phones = array_unique(array_map([Text::class, 'phone'], $d['phones']));
                $q->whereIn('phone', $phones);
            } else {
                $q->where('group_name', $d['group_name']);
            }
            $contacts = $q->limit(5001)->get();
            abort_if(! $contacts->count() || $contacts->count() > 5000 || (isset($phones) && count($phones) !== $contacts->count()), 422, 'Use 1–5000 registered contacts');
            $id = DB::table('campaigns')->insertGetId([
                'tenant_id' => $t, 'series_id' => $d['series_id'] ?? null, 'name' => $d['name'],
                'assignment_id' => $d['assignment_id'], 'body' => $d['body'], 'group_name' => $d['group_name'] ?? null,
                'scheduled_at' => isset($d['scheduled_at']) ? CarbonImmutable::parse($d['scheduled_at'])->utc() : now()->startOfSecond(),
                'request_key' => $key, 'fingerprint' => $fingerprint,
            ]);
            $allowed = DB::table('consents')->where('tenant_id', $t)->whereIn('contact_id', $contacts->pluck('id'))->selectRaw('distinct on (contact_id) contact_id, granted')->orderBy('contact_id')->orderByDesc('id')->get()->pluck('granted', 'contact_id');
            $blocked = DB::table('suppressions')->where('tenant_id', $t)->whereIn('phone', $contacts->pluck('phone'))->pluck('id', 'phone');
            foreach ($contacts->chunk(250) as $chunk) {
                $batch = [];
                foreach ($chunk as $contact) {
                    $body = str_replace('{{name}}', $contact->name, $d['body']);
                    $status = $allowed->get($contact->id) && ! $blocked->has($contact->phone) ? 'draft' : 'suppressed';
                    $batch[] = ['campaign_id' => $id, 'tenant_id' => $t, 'contact_id' => $contact->id, 'body' => $body, 'status' => $status] + Text::measure($body);
                }
                DB::table('messages')->insert($batch);
            }
            Access::audit('campaign.drafted', $id);

            return compact('id');
        });
    }

    public function change(Request $r, int $id)
    {
        $action = $r->validate(['action' => 'required|in:approve,pause,resume,cancel'])['action'];
        $t = $r->user()->tenant_id;
        if (in_array($action, ['approve', 'resume'])) {
            abort_unless(in_array('approve', Access::abilities($r->user())), 403);
        }

        return DB::transaction(function () use ($action, $t, $id) {
            $c = DB::table('campaigns')->where('tenant_id', $t)->lockForUpdate()->find($id);
            abort_unless($c, 404);
            $allowed = ['approve' => ['draft'], 'pause' => ['scheduled', 'active'], 'resume' => ['paused'], 'cancel' => ['active', 'draft', 'scheduled', 'paused']];
            abort_unless(in_array($c->status, $allowed[$action]), 409);
            $q = DB::table('messages')->where('campaign_id', $id);
            $status = match ($action) {
                'cancel' => 'cancelled','pause' => 'paused',default => now()->lt($c->scheduled_at) ? 'scheduled' : 'active'
            };
            if ($action === 'approve' && ! $q->where('status', 'draft')->update(['status' => 'queued', 'updated_at' => now()])) {
                $status = 'failed';
            }
            if ($action === 'cancel') {
                $q->whereIn('status', ['draft', 'queued'])->update(['status' => 'cancelled', 'updated_at' => now()]);
            }
            DB::table('campaigns')->where('id', $id)->update(compact('status'));
            Access::audit('campaign.'.$status, $id);

            return compact('status');
        });
    }

    public function show(Request $r, int $id)
    {
        $t = $r->user()->tenant_id;
        $table = $r->is('*/messages/*') ? 'messages' : 'campaigns';
        $item = DB::table($table)->where('tenant_id', $t)->find($id);
        abort_unless($item, 404);

        return ['id' => $id, 'status' => $item->status, 'messages' => DB::table('messages')->where('tenant_id', $t)->where($table === 'messages' ? 'id' : 'campaign_id', $id)->select('id', 'status', 'segments', 'encoding')->orderBy('id')->paginate(100)];
    }

    public function cancel(Request $r, int $id)
    {
        $t = $r->user()->tenant_id;
        $q = DB::table('messages')->where('tenant_id', $t)->where('id', $id);
        abort_unless($q->exists(), 404);
        abort_unless($q->whereIn('status', ['draft', 'queued'])->update(['status' => 'cancelled', 'updated_at' => now()]), 409);
        Access::audit('message.cancelled', $id);

        return ['status' => 'cancelled'];
    }
}
