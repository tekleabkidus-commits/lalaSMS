<?php

namespace App\Http\Controllers;

use App\Access;
use App\Sending\Engine;
use App\Sending\Numbers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Groups of phone numbers, and the numbers that must never be texted. */
class Groups
{
    public static function read(Request $r): Numbers
    {
        set_time_limit(120);
        $r->validate(['numbers' => 'nullable|string|max:8000000', 'file' => 'nullable|file|max:20480|extensions:csv,txt,xlsx']);
        $numbers = (new Numbers)->text($r->input('numbers') ?? '');

        return $r->hasFile('file') ? $numbers->file($r->file('file')) : $numbers;
    }

    private function own(Request $r, int $id): object
    {
        return DB::table('groups')->where('tenant_id', Access::tenant())->find($id) ?? abort(404);
    }

    private function add(int $group, array $phones): int
    {
        $n = 0;
        foreach (array_chunk($phones, 5000) as $chunk) {
            $n += DB::table('group_numbers')->insertOrIgnore(array_map(fn ($p) => ['group_id' => $group, 'phone' => $p], $chunk));
        }

        return $n;
    }

    public function index(Request $r)
    {
        $t = Access::tenant();

        return ['groups' => DB::table('groups as g')->where('tenant_id', $t)->select('id', 'name', 'created_at')
            ->selectSub(DB::table('group_numbers')->selectRaw('count(*)')->whereColumn('group_id', 'g.id'), 'numbers')->orderBy('name')->get(),
            'blocked' => DB::table('suppressions')->where('tenant_id', $t)->count()];
    }

    /** Count what was pasted or uploaded, before saving or sending it. */
    public function check(Request $r)
    {
        return self::read($r)->summary();
    }

    public function create(Request $r)
    {
        $t = Access::tenant();
        $name = trim($r->validate(['name' => ['required', 'string', 'max:80', Rule::unique('groups')->where('tenant_id', $t)]], ['name.unique' => 'You already have a group with this name.'])['name']);
        $numbers = self::read($r);
        abort_unless($numbers->all(), 422, 'No valid phone numbers found.');

        return DB::transaction(function () use ($t, $name, $numbers) {
            $id = DB::table('groups')->insertGetId(['tenant_id' => $t, 'name' => $name]);
            $added = $this->add($id, $numbers->all());
            Access::audit('group.created', $id);

            return ['id' => $id, 'added' => $added] + $numbers->summary();
        });
    }

    public function show(Request $r, int $id)
    {
        $group = $this->own($r, $id);
        $find = preg_replace('/\D/', '', (string) $r->query('find'));

        return ['id' => $group->id, 'name' => $group->name] + DB::table('group_numbers')->where('group_id', $id)
            ->when($find !== '', fn ($q) => $q->where('phone', 'like', '%'.ltrim($find, '0').'%'))->orderBy('phone')->paginate(50, ['phone'])->toArray();
    }

    public function export(Request $r, int $id)
    {
        $group = $this->own($r, $id);
        Access::audit('group.downloaded', $id);

        return response()->streamDownload(function () use ($id) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['number'], escape: '');
            foreach (DB::table('group_numbers')->where('group_id', $id)->select('phone')->lazyById(5000, 'phone') as $n) {
                fputcsv($out, [ltrim($n->phone, '+')], escape: '');
            }
            fclose($out);
        }, (Str::slug($group->name) ?: "group-$id").'.csv', ['Content-Type' => 'text/csv']);
    }

    public function change(Request $r, int $id)
    {
        $group = $this->own($r, $id);
        $d = $r->validate(['action' => 'required|in:add,remove,rename,delete', 'phone' => 'required_if:action,remove|string',
            'name' => ['required_if:action,rename', 'string', 'max:80', Rule::unique('groups')->where('tenant_id', $group->tenant_id)->ignore($id)]]);
        if ($d['action'] === 'add') {
            $numbers = self::read($r);
            abort_unless($numbers->all(), 422, 'No valid phone numbers found.');

            return ['added' => DB::transaction(fn () => $this->add($id, $numbers->all()))] + $numbers->summary();
        }
        match ($d['action']) {
            'remove' => DB::table('group_numbers')->where(['group_id' => $id, 'phone' => $d['phone']])->delete(),
            'rename' => DB::table('groups')->where('id', $id)->update(['name' => trim($d['name'])]),
            'delete' => DB::table('groups')->where('id', $id)->delete(),
        };
        Access::audit('group.'.$d['action'], $id);

        return ['ok' => true];
    }

    public function blocked(Request $r)
    {
        $find = preg_replace('/\D/', '', (string) $r->query('find'));

        return DB::table('suppressions')->where('tenant_id', Access::tenant())
            ->when($find !== '', fn ($q) => $q->where('phone', 'like', '%'.ltrim($find, '0').'%'))
            ->orderByDesc('id')->paginate(50, ['id', 'phone', 'reason', 'created_at']);
    }

    public function block(Request $r, Engine $engine)
    {
        $numbers = self::read($r);
        abort_unless($numbers->all(), 422, 'No valid phone numbers found.');
        $added = DB::transaction(fn () => $engine->block(Access::tenant(), $numbers->all(), 'Added by '.$r->user()->name));
        Access::audit('numbers.blocked', $added);

        return ['added' => $added] + $numbers->summary();
    }

    public function unblock(Request $r, int $id)
    {
        abort_unless(DB::table('suppressions')->where(['tenant_id' => Access::tenant(), 'id' => $id])->delete(), 404);
        Access::audit('number.unblocked', $id);

        return ['ok' => true];
    }
}
