<?php

namespace App\Http\Controllers;

use App\Access;
use App\Sending\Engine;
use App\Sending\Text;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class Sends
{
    public function __construct(private Engine $engine) {}

    private function own(Request $r, int $id): object
    {
        return DB::table('sends')->where('tenant_id', Access::tenant())->find($id) ?? abort(404);
    }

    /** SIM ids that belong to this tenant's own connected phones. */
    private function sims(Request $r): array
    {
        $ids = array_values(array_unique($r->validate(['sims' => 'required|array|min:1|max:500', 'sims.*' => 'integer'], ['sims.required' => 'Choose at least one SIM.'])['sims']));
        $own = DB::table('sims as s')->join('devices as d', 'd.id', 's.device_id')->whereIn('s.id', $ids)
            ->where(['d.tenant_id' => Access::tenant(), 'd.revoked' => false])->count();
        abort_unless($own === count($ids), 422, 'One of the chosen SIMs is no longer connected.');

        return $ids;
    }

    public function home(Request $r)
    {
        $t = Access::tenant();
        $this->engine->tidy($t);
        $today = DB::table('texts')->where('tenant_id', $t)->where('updated_at', '>=', Phones::today($t))->whereIn('status', ['sent', 'failed', 'unconfirmed'])
            ->selectRaw('status,count(*) as n')->groupBy('status')->pluck('n', 'status');

        return ['today' => ['sent' => $today['sent'] ?? 0, 'failed' => $today['failed'] ?? 0, 'unconfirmed' => $today['unconfirmed'] ?? 0],
            'waiting' => DB::table('texts')->join('sends', 'sends.id', 'texts.send_id')->where(['sends.tenant_id' => $t, 'sends.status' => 'sending'])->whereIn('texts.status', ['queued', 'sending'])->count(),
            'minute' => DB::table('texts')->where(['tenant_id' => $t, 'status' => 'sent'])->where('updated_at', '>=', now()->subMinute())->count(),
            'phones' => Phones::list($t), 'sends' => $this->rows($t)->whereIn('x.status', ['sending', 'paused'])->limit(10)->get()->map($this->shape(...))];
    }

    /** Sends chosen by the reports page. With a group, only that group's numbers are counted. */
    public function list(callable $chosen, ?int $group)
    {
        return $chosen($this->rows(null, $group))->join('tenants as t', 't.id', 'x.tenant_id')->addSelect('x.tenant_id', 't.name as tenant')
            ->paginate(20)->through($this->shape(...));
    }

    private function rows(?int $tenant, ?int $group = null)
    {
        $part = $group ? " and groups @> array[$group]::bigint[]" : '';
        $count = fn (string $as, array $states) => DB::raw('(select count(*) from texts where send_id=x.id and status in (\''.implode("','", $states)."')$part) as $as");

        return DB::table('sends as x')->leftJoin('users as u', 'u.id', 'x.user_id')->when($tenant, fn ($q) => $q->where('x.tenant_id', $tenant))->orderByDesc('x.id')
            ->select('x.id', 'x.body', 'x.segments', 'x.status', 'x.audience', $group ? DB::raw("(select count(*) from texts where send_id=x.id$part) as total") : 'x.total', $group ? $count('blocked', ['blocked']) : 'x.blocked', 'x.starts_at', 'x.finished_at', 'x.created_at', 'u.name as sender',
                $count('sent', ['sent']), $count('failed', ['failed']), $count('unconfirmed', ['unconfirmed']), $count('waiting', ['queued', 'sending']), $count('cancelled', ['cancelled']));
    }

    private function shape(object $s): object
    {
        if ($s->status === 'sending' && now()->lt($s->starts_at)) {
            $s->status = 'scheduled';
        }

        return $s;
    }

    public function measure(Request $r)
    {
        return Text::measure($r->validate(['body' => 'required|string|max:1000'])['body']);
    }

    public function create(Request $r)
    {
        $d = $r->validate(['body' => 'required|string|max:1000', 'groups' => 'nullable|array|max:100', 'groups.*' => 'integer', 'starts_at' => 'nullable|date|after:now', 'key' => 'required|uuid']);
        $t = Access::tenant();
        $same = DB::table('sends')->where(['tenant_id' => $t, 'request_key' => $d['key']])->value('id');
        if ($same) {
            return ['id' => $same]; // The same tap arrived twice.
        }
        $sims = $this->sims($r);
        $groups = array_values(array_unique($d['groups'] ?? []));
        abort_unless(DB::table('groups')->where('tenant_id', $t)->whereIn('id', $groups)->count() === count($groups), 422, 'One of the groups no longer exists.');
        $numbers = Groups::read($r)->all();
        abort_unless($groups || $numbers, 422, 'Choose a group or add phone numbers.');
        $at = isset($d['starts_at']) ? CarbonImmutable::parse($d['starts_at'])->utc() : null;
        $id = $this->engine->create(DB::table('tenants')->find($t), $r->user()->id, trim($d['body']), $groups, $numbers, $sims, $at, $d['key']);
        $this->engine->tidy($t);

        return ['id' => $id];
    }

    public function show(Request $r, int $id)
    {
        $this->own($r, $id);
        $t = Access::tenant();
        $this->engine->tidy($t);
        $send = $this->shape($this->rows($t)->where('x.id', $id)->first());
        $chosen = DB::table('send_sims')->where('send_id', $id)->pluck('sim_id')->all();
        $counts = DB::table('texts')->where('send_id', $id)->whereNotNull('sim_id')->selectRaw("sim_id, count(*) filter(where status='sent') as sent,
            count(*) filter(where status='failed') as failed, count(*) filter(where status='sent' and updated_at >= ?) as minute", [now()->subMinute()])->groupBy('sim_id')->get()->keyBy('sim_id');
        $sims = [];
        foreach (Phones::list($t) as $phone) {
            foreach ($phone['sims'] as $sim) {
                $sims[] = ['device' => $phone['name'], 'chosen' => in_array($sim['id'], $chosen, true),
                    'sent' => (int) ($counts[$sim['id']]->sent ?? 0), 'failed' => (int) ($counts[$sim['id']]->failed ?? 0), 'speed' => (int) ($counts[$sim['id']]->minute ?? 0)] + $sim;
            }
        }
        $tenant = DB::table('tenants')->find($t);
        $send->notice = $send->status !== 'sending' ? null : match (true) {
            Engine::quiet($tenant) => 'Paused for quiet hours until '.sprintf('%02d:00', $tenant->quiet_end),
            ! array_filter($sims, fn ($s) => $s['chosen'] && $s['state'] === 'ready') => 'Waiting: none of the chosen SIMs can send right now. Sending continues by itself when one is ready.',
            default => null,
        };

        return ['send' => $send, 'sims' => $sims,
            'reasons' => DB::table('texts')->where('send_id', $id)->whereIn('status', ['failed', 'unconfirmed'])->selectRaw('status,error,count(*) as n')->groupBy('status', 'error')->orderByDesc('n')->limit(8)->get()];
    }

    private function texts(int $id, ?string $status)
    {
        return DB::table('texts as m')->leftJoin('sims as s', 's.id', 'm.sim_id')->leftJoin('devices as d', 'd.id', 's.device_id')->where('m.send_id', $id)
            ->when($status, fn ($q) => $status === 'waiting' ? $q->whereIn('m.status', ['queued', 'sending']) : $q->where('m.status', $status))
            ->select('m.id', 'm.phone', 'm.status', 'm.tries', 'm.error', 'm.updated_at', 's.operator', 'd.name as device');
    }

    public function numbers(Request $r, int $id)
    {
        $this->own($r, $id);
        $d = $r->validate(['status' => 'nullable|in:waiting,sent,failed,unconfirmed,blocked,cancelled', 'find' => 'nullable|string|max:20']);
        $find = ltrim(preg_replace('/\D/', '', $d['find'] ?? ''), '0');

        return $this->texts($id, $d['status'] ?? null)->when($find !== '', fn ($q) => $q->where('m.phone', 'like', "%$find%"))->orderBy('m.id')->paginate(50);
    }

    public function export(Request $r, int $id)
    {
        $this->own($r, $id);
        $zone = DB::table('tenants')->where('id', Access::tenant())->value('timezone');

        return response()->streamDownload(function () use ($id, $zone) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['number', 'result', 'reason', 'attempts', 'phone', 'network', 'time'], escape: '');
            foreach ($this->texts($id, null)->lazyById(2000, 'm.id', 'id') as $t) {
                // Leading + - = @ would be read as formulas by Excel.
                fputcsv($out, [ltrim($t->phone, '+'), $t->status, $t->error, $t->tries, preg_replace('/^[=+@-]+/', '', (string) $t->device), $t->operator,
                    CarbonImmutable::parse($t->updated_at)->setTimezone($zone)->format('Y-m-d H:i:s')], escape: '');
            }
            fclose($out);
        }, "lalasms-send-$id.csv", ['Content-Type' => 'text/csv']);
    }

    public function change(Request $r, int $id)
    {
        $d = $r->validate(['action' => 'required|in:pause,resume,cancel,retry_failed,resend_unconfirmed,sims,start_now']);
        $this->own($r, $id);
        $sims = $d['action'] === 'sims' ? $this->sims($r) : [];

        return DB::transaction(function () use ($d, $id, $sims) {
            $send = DB::table('sends')->lockForUpdate()->find($id);
            $texts = DB::table('texts')->where('send_id', $id);
            $open = in_array($send->status, ['sending', 'paused'], true);
            switch ($d['action']) {
                case 'pause':
                case 'resume':
                    abort_unless($open, 409, 'This send has already finished.');
                    DB::table('sends')->where('id', $id)->update(['status' => $d['action'] === 'pause' ? 'paused' : 'sending']);
                    break;
                case 'start_now':
                    abort_unless($open, 409, 'This send has already finished.');
                    DB::table('sends')->where('id', $id)->update(['starts_at' => now(), 'status' => 'sending']);
                    break;
                case 'cancel':
                    abort_unless($open, 409, 'This send has already finished.');
                    $texts->where('status', 'queued')->update(['status' => 'cancelled', 'updated_at' => now()]);
                    DB::table('sends')->where('id', $id)->update(['status' => 'cancelled', 'finished_at' => now()]);
                    break;
                case 'sims':
                    DB::table('send_sims')->where('send_id', $id)->delete();
                    DB::table('send_sims')->insert(array_map(fn ($sim) => ['send_id' => $id, 'sim_id' => $sim], $sims));
                    break;
                default:
                    abort_if($send->status === 'cancelled', 409, 'This send was cancelled.');
                    $n = $texts->where('status', $d['action'] === 'retry_failed' ? 'failed' : 'unconfirmed')
                        ->whereNotIn('phone', DB::table('suppressions')->select('phone')->where('tenant_id', $send->tenant_id))
                        ->update(['status' => 'queued', 'tries' => 0, 'error' => null, 'lease' => null, 'next_try' => now(), 'updated_at' => now()]);
                    abort_unless($n, 409, 'There is nothing to resend.');
                    DB::table('sends')->where('id', $id)->update(['status' => $send->status === 'paused' ? 'paused' : 'sending', 'finished_at' => null]);
            }
            Access::audit('send.'.$d['action'], $id);

            return ['ok' => true];
        });
    }
}
