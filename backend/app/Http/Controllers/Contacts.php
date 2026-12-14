<?php

namespace App\Http\Controllers;

use App\Access;
use App\Domain\Messaging\Text;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Reader;

class Contacts
{
    public function index(Request $r, string $page)
    {
        $q = DB::table($page)->where('tenant_id', $r->user()->tenant_id);
        if ($page === 'contacts') {
            $q->selectRaw('contacts.*, (select granted from consents where contact_id=contacts.id and tenant_id=contacts.tenant_id order by id desc limit 1) as consent');
        }

        return $q->orderByDesc('id')->paginate(50);
    }

    public function save(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:120', 'phone' => 'required|string', 'group_name' => 'nullable|string|max:100']);
        $d['phone'] = Text::phone($d['phone']);
        $t = $r->user()->tenant_id;
        $created = DB::table('contacts')->insertOrIgnore($d + ['tenant_id' => $t]);
        abort_unless($created, 409, 'Duplicate number');
        $id = DB::table('contacts')->where(['tenant_id' => $t, 'phone' => $d['phone']])->value('id');
        Access::audit('contact.created', $id);

        return compact('id');
    }

    public function upload(Request $r)
    {
        $r->validate(['file' => 'required|file|max:2048|mimes:csv,txt,xlsx']);
        $file = $r->file('file');
        $xlsx = strtolower($file->getClientOriginalExtension()) === 'xlsx';
        if ($xlsx) {
            $zip = new \ZipArchive;
            abort_unless($zip->open($file->path()) === true, 422);
            $bytes = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $bytes += $zip->statIndex($i)['size'];
            }
            abort_if($bytes > 16000000 || $zip->numFiles > 500, 422);
            $zip->close();
        }
        $reader = $xlsx ? new Reader : new \OpenSpout\Reader\CSV\Reader;
        $reader->open($file->path());
        $invalid = [];
        $rows = [];
        $count = 0;
        $seen = 0;
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $cells = $row->toArray();
                    if (++$count === 1) {
                        abort_unless(array_slice($cells, 0, 2) === ['phone', 'name'], 422, 'Expected phone,name,group');

                        continue;
                    }
                    abort_if($count > 5001, 422, 'Maximum 5000 contacts');
                    try {
                        $phone = Text::phone((string) ($cells[0] ?? ''));
                        $name = trim((string) ($cells[1] ?? ''));
                        $group = trim((string) ($cells[2] ?? ''));
                        if (! $name || mb_strlen($name) > 120 || mb_strlen($group) > 100) {
                            $invalid[] = $count;

                            continue;
                        }
                        $seen++;
                        $rows[$phone] = ['tenant_id' => $r->user()->tenant_id, 'phone' => $phone, 'name' => $name, 'group_name' => $group];
                    } catch (ValidationException) {
                        $invalid[] = $count;
                    }
                }
                break;
            }
        } finally {
            $reader->close();
        }
        $added = DB::transaction(function () use ($rows) {
            $n = 0;
            foreach (array_chunk($rows, 500) as $batch) {
                $n += DB::table('contacts')->insertOrIgnore($batch);
            }
            Access::audit('contacts.imported', $n);

            return $n;
        });

        return ['added' => $added, 'duplicates' => $seen - $added, 'invalid_rows' => $invalid];
    }

    public function consent(Request $r, int $id)
    {
        $d = $r->validate(['source' => 'required|string|max:200', 'granted' => 'required|boolean']);
        $tenant = $r->user()->tenant_id;

        return DB::transaction(function () use ($d, $tenant, $id) {
            $contact = DB::table('contacts')->where('tenant_id', $tenant)->lockForUpdate()->find($id);
            abort_unless($contact, 404);
            DB::table('consents')->insert($d + ['tenant_id' => $tenant, 'contact_id' => $id]);
            if (! $d['granted']) {
                DB::table('suppressions')->insertOrIgnore(['tenant_id' => $tenant, 'phone' => $contact->phone, 'reason' => $d['source']]);
            }
            Access::audit($d['granted'] ? 'consent.logged' : 'optout', $id);

            return ['ok' => true];
        });
    }

    public function template(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:100', 'body' => 'required|string|max:1600']);
        $id = DB::table('templates')->insertGetId($d + ['tenant_id' => $r->user()->tenant_id]);
        Access::audit('template.created', $id);

        return compact('id');
    }
}
