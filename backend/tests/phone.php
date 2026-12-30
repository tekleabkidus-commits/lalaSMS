<?php

// Small helper for android/e2e.sh. Works on the test database only.

use App\Phones\Login;
use App\Sending\Engine;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
(require __DIR__.'/../bootstrap/app.php')->make(Kernel::class)->bootstrap();
if (! in_array(DB::getDatabaseName(), ['lala_browser', 'lala_test'], true)) {
    exit("Refusing to run outside the test database\n");
}
$tenant = DB::table('tenants')->first();
switch ($argv[1]) {
    case 'seed':
        $login = Login::fresh('Test phones');
        DB::table('tenants')->insert(['name' => 'Test phones'] + $login);
        echo $login['phone_username'].' '.decrypt($login['phone_password'])."\n";
        break;
    case 'send':
        $numbers = array_map(fn ($i) => '+2519'.str_pad((string) ($argv[3] + $i), 8, '0', STR_PAD_LEFT), range(1, (int) $argv[2]));
        echo (new Engine)->create($tenant, null, $argv[4], [], $numbers, DB::table('sims')->where('available', true)->pluck('id')->all(), null, (string) Str::uuid())."\n";
        break;
    case 'counts':
        (new Engine)->tidy($tenant->id);
        echo json_encode(DB::table('texts')->where('send_id', $argv[2])->selectRaw('status,count(*) as n')->groupBy('status')->orderBy('status')->pluck('n', 'status')),
        ' '.DB::table('sends')->where('id', $argv[2])->value('status')."\n";
        break;
    case 'show':
        print_r(DB::table('devices')->get(['name', 'health', 'last_seen'])->all());
        print_r(DB::table('sims')->get(['operator', 'network', 'ready', 'signal', 'rate', 'streak', 'problem', 'resting_until', 'phone'])->all());
        print_r(DB::table('texts')->whereNotNull('error')->limit(5)->get(['status', 'tries', 'error'])->all());
        echo 'blocked: '.DB::table('suppressions')->pluck('phone')->implode(',')."\n";
}
