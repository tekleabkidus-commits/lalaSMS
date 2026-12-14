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
    public function senders(Request $r)
    {
        return DB::table('assignments as a')->join('sims as s', 'a.sim_id', '=', 's.id')->where('a.tenant_id', $r->user()->tenant_id)->where('a.active', true)->where('s.approved', true)->select('a.id', 's.phone', 's.operator', 's.shared', 's.available')->orderBy('a.id')->paginate(50);
    }

    public function preview(Request $r)
    {
        $body = $r->validate(['body' => 'required|string|max:1600'])['body'];

        return Text::measure($body);
    }

    public function submit(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:100', 'assignment_id' => 'required|integer', 'body' => 'required|string|max:1600', 'scheduled_at' => 'nullable|date', 'phones' => 'required_without:group_name|array|max:5000', 'phones.*' => 'required|string|max:30', 'group_name' => 'required_without:phones|nullable|string|max:100']);
        $key = $r->header('Idempotency-Key');
        abort_unless(is_string($key) && Str::isUuid($key), 422, 'Provide a UUID Idempotency-Key');
        $fingerprint = hash('sha256', json_encode($d));
        $t = $r->user()->tenant_id;

        return DB::transaction(function () use ($t, $d, $key, $fingerprint) {
            DB::table('tenants')->lockForUpdate()->find($t);
            $existing = DB::table('campaigns')->where(['tenant_id' => $t, 'request_key' => $key])->first();
            if ($existing) {
                abort_if($existing->fingerprint !== $fingerprint, 409);

                return ['id' => $existing->id];
            }
            abort_unless(DB::table('assignments')->where(['tenant_id' => $t, 'active' => true, 'id' => $d['assignment_id']])->exists(), 422, 'No authorized sender');
            $q = DB::table('contacts')->where('tenant_id', $t);
            if (! empty($d['phones'])) {
                $phones = array_unique(array_map([Text::class, 'phone'], $d['phones']));
                $q->whereIn('phone', $phones);
            } else {
                $q->where('group_name', $d['group_name']);
            }
            $contacts = $q->limit(5001)->get();
            abort_if(! $contacts->count() || $contacts->count() > 5000 || (isset($phones) && count($phones) !== $contacts->count()), 422, 'Use 1–5000 registered contacts');
            $id = DB::table('campaigns')->insertGetId(['tenant_id' => $t, 'name' => $d['name'], 'assignment_id' => $d['assignment_id'], 'body' => $d['body'], 'scheduled_at' => CarbonImmutable::parse($d['scheduled_at'] ?? 'now')->utc(), 'request_key' => $key, 'fingerprint' => $fingerprint]);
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
