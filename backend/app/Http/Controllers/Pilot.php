<?php

namespace App\Http\Controllers;

use App\Access;
use App\Domain\Messaging\MessageState as State;
use App\Domain\Messaging\Simulation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class Pilot
{
    private function candidate(int $id): object
    {
        $config = config('lala.pilot');
        $job = DB::table('messages as m')
            ->join('contacts as p', 'p.id', 'm.contact_id')
            ->join('campaigns as c', 'c.id', 'm.campaign_id')
            ->join('assignments as a', 'a.id', 'c.assignment_id')
            ->join('sims as s', 's.id', 'a.sim_id')
            ->join('devices as d', 'd.id', 's.device_id')
            ->join('tenants as t', 't.id', 'm.tenant_id')
            ->where(['m.id' => $id, 'm.status' => 'queued', 'c.status' => 'active', 'a.active' => true, 't.active' => true,
                's.available' => true, 's.approved' => true, 'd.revoked' => false, 'd.paused' => false])
            ->where('c.scheduled_at', '<=', now())->where(function ($q) {
                $q->where('m.pilot', false)->orWhere('m.updated_at', '>', now()->subDay());
            })
            ->select('m.id', 'm.pilot', 'm.tenant_id', 'm.body', 'm.segments', 'p.phone', 's.subscription', 's.device_id', 'p.id as contact')->first();
        abort_unless($job && $job->tenant_id === ($config['tenant'] ?? null)
            && $job->device_id === ($config['device'] ?? null)
            && in_array($job->phone, $config['recipients'] ?? [], true), 404);
        abort_unless(DB::table('consents')->where('contact_id', $job->contact)->latest('id')->value('granted')
            && ! DB::table('suppressions')->where(['phone' => $job->phone, 'tenant_id' => $job->tenant_id])->exists(), 409);

        return $job;
    }

    public function enable(Request $request, int $id)
    {
        abort_unless($request->user()->role === 'owner' && $request->input('confirmation') === 'SEND REAL SMS', 403);
        $job = $this->candidate($id);
        abort_unless($job->tenant_id === $request->user()->tenant_id, 404);
        abort_unless(DB::table('messages')->where(['id' => $id, 'status' => 'queued', 'pilot' => false])->update(['pilot' => true, 'updated_at' => now()]), 409);
        Access::audit('pilot.enabled', $id, $job->tenant_id);

        return ['pilot' => true];
    }

    public function device(Request $request, string $action, Simulation $dispatcher)
    {
        $device = Gateway::enabledDevices()->where('credential', hash('sha256', $request->bearerToken() ?? ''))->value('id');
        abort_unless($device, 401);
        if (in_array($action, ['reply', 'stop'], true)) {
            return $this->inbound($request, $device, $action);
        }
        if ($action === 'queue') {
            abort_unless($device === config('lala.pilot.device'), 403);
            $jobs = DB::table('messages as m')->join('campaigns as c', 'c.id', 'm.campaign_id')
                ->join('assignments as a', 'a.id', 'c.assignment_id')->join('sims as s', 's.id', 'a.sim_id')
                ->where(['m.pilot' => true, 'm.tenant_id' => config('lala.pilot.tenant'), 'm.status' => 'queued', 'c.status' => 'active', 's.device_id' => $device])
                ->where('m.updated_at', '>', now()->subDay())->orderBy('m.id')->limit(50)
                ->get(['m.id', 'm.segments', 'c.id as campaign_id', 'c.name', 's.subscription']);

            // Return queue metadata only. Recipient numbers and text still require review.
            return response()->json(['ids' => $jobs->pluck('id'), 'jobs' => $jobs])
                ->header('Cache-Control', 'no-store');
        }
        if ($action === 'result') {
            return $this->result($request, $device, $dispatcher);
        }
        $id = $request->validate(['id' => 'required|integer|min:1'])['id'];
        $job = $this->candidate($id);
        abort_unless($job->pilot && $job->device_id === $device, 404);
        $review = ['id' => $job->id, 'subscription' => $job->subscription, 'body' => $job->body, 'phone' => $job->phone, 'segments' => $job->segments];
        if ($action === 'review') {
            return response()->json($review)->header('Cache-Control', 'no-store');
        }
        foreach ($review as $key => $value) {
            abort_unless($request->input($key) === $value, 409);
        }

        return $dispatcher->dispatch($job->id, $review + ['device' => $device]);
    }

    private function inbound(Request $request, int $device, string $action): array
    {
        $attempt = $request->validate(['attempt' => 'required|uuid'])['attempt'];

        return DB::transaction(function () use ($request, $device, $action, $attempt) {
            $row = DB::table('attempts as a')->join('sims as s', 's.id', 'a.sim_id')
                ->join('messages as m', 'm.id', 'a.message_id')
                ->where(['a.id' => $attempt, 'a.pilot' => true, 's.device_id' => $device])
                ->select('m.contact_id', 'a.tenant_id', 'a.created_at')->first();
            abort_unless($row, 404);
            $t = $row->tenant_id;
            $c = DB::table('contacts')->where('tenant_id', $t)->lockForUpdate()->find($row->contact_id);
            if ($action === 'stop') {
                if (DB::table('suppressions')->insertOrIgnore(['tenant_id' => $t, 'phone' => $c->phone, 'reason' => 'Inbound STOP'])) {
                    DB::table('consents')->insert(['tenant_id' => $t, 'contact_id' => $c->id, 'source' => 'Inbound STOP', 'granted' => false]);
                    DB::table('messages')->where('contact_id', $c->id)->whereIn('status', ['queued', 'draft'])->update(['status' => 'suppressed', 'updated_at' => now()]);
                    Access::audit('pilot.stop', $c->id, $t);
                }

                return ['suppressed' => true];
            }
            abort_unless(now()->subDays(7)->lte($row->created_at) && config('lala.pilot.tenant') === $t
                && config('lala.pilot.device') === $device && in_array($c->phone, config('lala.pilot.recipients', []), true), 403);
            $d = $request->validate(['external_id' => 'required|uuid', 'body' => 'required|string|max:1600']);
            abort_if(preg_match('/\b(otp|pin|password|passcode|bank|verification|account|code)\b|\p{N}{4,}/iu', $d['body']), 422);
            if (DB::table('replies')->insertOrIgnore(['tenant_id' => $t, 'attempt_id' => $attempt, 'external_id' => $d['external_id'], 'body' => encrypt($d['body'])])) {
                Access::audit('pilot.reply', $attempt, $t);
            }

            return ['received' => true];
        }, 3);
    }

    public function inbox(Request $request)
    {
        $t = $request->user()->tenant_id;
        Access::audit('inbox.read', null, $t);

        $results = DB::table('replies as r')->join('attempts as a', 'a.id', 'r.attempt_id')
            ->join('messages as m', 'm.id', 'a.message_id')->join('contacts as c', 'c.id', 'm.contact_id')
            ->join('campaigns as p', 'p.id', 'm.campaign_id')->where('r.tenant_id', $t)
            ->select('r.id', 'c.name', 'c.phone', 'r.body', 'r.status', 'p.assignment_id', 'p.series_id as campaign_id', 'r.created_at')
            ->orderByDesc('r.id')->paginate(50)->through(function ($r) {
                $r->body = decrypt($r->body);

                return $r;
            });

        return response()->json($results)->header('Cache-Control', 'no-store');
    }

    public function resolve(Request $request, int $id)
    {
        abort_unless(DB::table('replies')->where(['tenant_id' => $request->user()->tenant_id, 'id' => $id])->update(['status' => 'resolved']), 404);
        Access::audit('inbox.resolved', $id);

        return ['status' => 'resolved'];
    }

    public function retry(Request $request, int $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $t = $request->user()->tenant_id;
            $source = DB::table('messages')->where(['tenant_id' => $t, 'pilot' => true, 'status' => 'failed'])->lockForUpdate()->find($id);
            abort_unless($source, 404);
            $attempt = DB::table('attempts')->where('message_id', $id)->first();
            $campaign = DB::table('campaigns')->find($source->campaign_id);
            abort_unless($attempt && $attempt->state === 'failed' && now()->subMinutes(5)->gte($source->updated_at)
                && ! str_starts_with($campaign->request_key, 'retry:') && $campaign->status !== 'cancelled', 409);
            $eligible = DB::table('segment_results')->where('attempt_id', $attempt->id)->whereIn('sent', [2, 4])->whereNull('delivery')->count();
            abort_unless($eligible === $source->segments, 409);
            $contact = DB::table('contacts')->find($source->contact_id);
            abort_if(DB::table('suppressions')->where(['tenant_id' => $t, 'phone' => $contact->phone])->exists()
                || ! DB::table('consents')->where('contact_id', $contact->id)->latest('id')->value('granted'), 409);
            $key = 'retry:'.$id;
            abort_if(DB::table('campaigns')->where(['tenant_id' => $t, 'request_key' => $key])->exists(), 409);
            $new = DB::table('campaigns')->insertGetId(['tenant_id' => $t, 'series_id' => $campaign->series_id, 'name' => 'Retry #'.$id, 'body' => $source->body,
                'assignment_id' => $campaign->assignment_id, 'request_key' => $key, 'fingerprint' => hash('sha256', $key), 'scheduled_at' => now()]);
            DB::table('messages')->insert(['campaign_id' => $new, 'contact_id' => $source->contact_id, 'body' => $source->body,
                'tenant_id' => $t, 'encoding' => $source->encoding, 'segments' => $source->segments, 'status' => 'draft']);
            Access::audit('pilot.retry_draft', $new, $t);

            return ['id' => $new];
        });
    }

    private function result(Request $request, int $device, Simulation $dispatcher): array
    {
        $d = $request->validate(['attempt' => 'required|uuid', 'index' => 'required|integer|min:0',
            'sent' => 'required_without:delivery|integer|between:-1,65535', 'delivery' => 'required_without:sent|integer|between:0,127',
            'modem' => 'sometimes|integer|between:-2147483648,2147483647']);

        return DB::transaction(function () use ($d, $device, $dispatcher) {
            $a = DB::table('attempts')->where('pilot', true)->lockForUpdate()->find($d['attempt']);
            abort_unless($a && $d['index'] < $a->segments && DB::table('sims')->where(['id' => $a->sim_id, 'device_id' => $device])->exists(), 404);
            $key = ['attempt_id' => $a->id, 'part' => $d['index']];
            $old = DB::table('segment_results')->where($key)->first();
            $fields = ['tenant_id' => $a->tenant_id, 'touched_at' => now()];
            foreach (['sent', 'modem', 'delivery'] as $field) {
                if (! isset($d[$field])) {
                    continue;
                }
                $prior = $old->$field ?? null;
                if ($prior === null || ($field === 'delivery' && $prior >= 32 && $prior < 64)) {
                    $fields[$field] = (int) $d[$field];
                } else {
                    abort_if($prior !== (int) $d[$field], 409);
                }
            }
            DB::table('segment_results')->updateOrInsert($key, $fields);
            $parts = DB::table('segment_results')->where('attempt_id', $a->id)->get();
            $ok = $parts->whereStrict('sent', -1)->count();
            $failed = $parts->whereNotNull('sent')->count() - $ok;
            $state = State::from($a->state);
            if (in_array($state, [State::Dispatching, State::Unknown], true)) {
                $next = match (true) {
                    $failed > 0 && $ok > 0 => State::Partial,
                    $failed === $a->segments => State::Failed,
                    $ok === $a->segments => State::Sent,
                    default => null
                };
                if ($next) {
                    $dispatcher->callback($a->id, $next, false, true);
                    $state = $next;
                }
            }
            if ($state === State::Sent) {
                if ($parts->whereStrict('delivery', 0)->count() === $a->segments) {
                    return $dispatcher->callback($a->id, State::Delivered, false, true);
                }
                if ($parts->where('delivery', '>=', 64)->isNotEmpty()) {
                    return $dispatcher->callback($a->id, State::DeliveryFailed, false, true);
                }
            }

            return ['status' => $state->value];
        }, 3);
    }
}
