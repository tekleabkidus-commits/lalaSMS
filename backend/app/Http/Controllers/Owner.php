<?php

namespace App\Http\Controllers;

use App\Access;
use App\Models\User;
use App\Sending\Engine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** What the platform owner needs to help tenants. */
class Owner
{
    /** Work inside a tenant's account without its password. Everything done there is recorded under the owner's own name. */
    public function open(Request $r, int $id)
    {
        $user = User::where(['tenant_id' => $id, 'active' => true])->whereIn('role', ['owner', 'administrator'])->orderByRaw("role='owner' desc")->orderBy('id')->first();
        abort_unless($user, 422, 'This tenant has no active owner.');
        $me = $r->user()->id;
        Access::audit('tenant.opened', $id, $id);
        Auth::login($user);
        $r->session()->put('owner', $me);

        return ['token' => csrf_token()];
    }

    public function leave(Request $r)
    {
        $owner = User::where('active', true)->whereNull('tenant_id')->find($r->session()->pull('owner'));
        abort_unless($owner, 403);
        Auth::login($owner);

        return ['token' => csrf_token()];
    }

    /** Messages saved for later use, of every tenant or one. */
    public function messages(Request $r)
    {
        $d = $r->validate(['tenant' => 'nullable|integer', 'find' => 'nullable|string|max:100']);

        return DB::table('templates as m')->join('tenants as t', 't.id', 'm.tenant_id')
            ->when($d['tenant'] ?? null, fn ($q, $t) => $q->where('m.tenant_id', $t))
            ->when($d['find'] ?? null, fn ($q, $f) => $q->where('m.body', 'ilike', '%'.addcslashes($f, '%_\\').'%'))
            ->orderByDesc('m.id')->paginate(30, ['m.id', 'm.body', 'm.tenant_id', 't.name as tenant']);
    }

    /** Everything that stops or slows a tenant right now, with what to do about it. */
    public function problems(Request $r)
    {
        $only = $r->validate(['tenant' => 'nullable|integer'])['tenant'] ?? null;
        $list = [];
        foreach (DB::table('tenants')->where('active', true)->when($only, fn ($q) => $q->where('id', $only))->orderBy('name')->get() as $t) {
            $add = function (string $level, string $text, string $help, ?int $send = null) use (&$list, $t) {
                $list[] = ['tenant_id' => $t->id, 'tenant' => $t->name, 'level' => $level, 'text' => $text, 'help' => $help, 'send' => $send];
            };
            $phones = Phones::list($t->id);
            if (! $phones) {
                $add('warn', 'No phone connected', 'Send them the how-to video, or open their account and use Phones, Connect a phone.');
            }
            $ready = [];
            foreach ($phones as $p) {
                if (! $p['online']) {
                    $add('bad', "{$p['name']} is offline", 'Check that the phone is on and has internet, then open LalaSMS on it.');

                    continue;
                }
                if ($p['default_app'] === false) {
                    $add('warn', "LalaSMS is not the default SMS app on {$p['name']}", 'Open LalaSMS on the phone and tap Continue. Until then Android allows only about 30 SMS a minute.');
                }
                if ($p['paused']) {
                    $add('warn', "{$p['name']} is paused", 'Open their account, Phones, Continue sending.');
                }
                if ($p['battery'] !== null && $p['battery'] < 15 && ! $p['charging']) {
                    $add('warn', "{$p['name']} has {$p['battery']}% battery", 'Plug the phone in.');
                }
                if (! $p['sims']) {
                    $add('bad', "No SIM found in {$p['name']}", 'Check the SIM card and allow the SMS and phone permissions in the app.');
                }
                foreach ($p['sims'] as $s) {
                    if ($s['state'] === 'ready') {
                        $ready[] = $s['id'];
                    } elseif (in_array($s['state'], ['problem', 'resting'], true)) {
                        $add($s['state'] === 'problem' ? 'bad' : 'warn', "{$p['name']}, {$s['operator']}: {$s['note']}", $s['state'] === 'resting'
                            ? 'The system tries this SIM again by itself. If it keeps failing, check its balance or SMS package.' : 'Check this SIM and the phone.');
                    }
                }
            }
            $stuck = DB::table('sends as x')->where(['x.tenant_id' => $t->id, 'x.status' => 'sending'])->where('x.starts_at', '<=', now())
                ->whereNotExists(fn ($q) => $q->from('send_sims')->whereColumn('send_id', 'x.id')->whereIn('sim_id', $ready))->limit(5)->get(['x.id', 'x.body']);
            foreach (Engine::quiet($t) ? [] : $stuck as $s) {
                $add('bad', 'A send is waiting: “'.mb_strimwidth($s->body, 0, 50, '…').'”', 'None of its SIMs can send. Fix the phones above, or open their account and change the SIMs of this send.', $s->id);
            }
            $failed = DB::table('texts')->where('tenant_id', $t->id)->whereIn('status', ['failed', 'unconfirmed'])->where('updated_at', '>=', now()->subDays(7))
                ->selectRaw('error,count(*) as n,max(send_id) as send')->groupBy('error')->orderByDesc('n')->limit(3)->get();
            foreach ($failed as $f) {
                $add('warn', number_format($f->n).' SMS not sent in the last 7 days: '.($f->error ?: 'no reason given'), 'Open the report to see the numbers and resend them.', (int) $f->send);
            }
        }
        usort($list, fn ($a, $b) => ($b['level'] === 'bad') <=> ($a['level'] === 'bad'));

        return ['problems' => $list];
    }
}
