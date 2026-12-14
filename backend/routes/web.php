<?php

use App\Access;
use App\Http\Controllers\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

Route::get('/', fn () => is_file(public_path('index.html')) ? response()->file(public_path('index.html')) : response()->json(['service' => 'LalaSMS', 'live_sms' => false]));
Route::get('csrf', fn () => ['token' => csrf_token()]);
use App\Http\Controllers\Security;

Route::post('login', [Security::class, 'login'])->middleware('throttle:6,1,login:');
Route::middleware(['auth', Access::class.':both,overview', 'throttle:10,1,security:'])->group(function () {
    Route::get('console/security', fn (Request $r) => ['data' => [['id' => $r->user()->id, 'email' => $r->user()->email, 'mfa' => (bool) $r->user()->mfa_secret]], 'total' => 1, 'last_page' => 1]);
    Route::post('console/security', [Security::class, 'manage']);
});
Route::post('logout', function (Request $r) {
    Auth::logout();
    $r->session()->invalidate();
    $r->session()->regenerateToken();

    return ['token' => csrf_token()];
});
Route::post('forgot', function (Request $r) {
    Password::sendResetLink($r->validate(['email' => 'required|email']));

    return ['ok' => true];
})->middleware('throttle:3,1,forgot:');
Route::post('reset', function (Request $r) {
    $status = Password::reset($r->validate(['email' => 'required|email', 'token' => 'required|string', 'password' => 'required|string|min:14|max:72|confirmed']), function ($user, $password) {
        $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();
    });
    abort_unless($status === Password::PASSWORD_RESET, 422);

    return ['ok' => true];
})->middleware('throttle:4,1,reset:');
Route::middleware(['auth', 'throttle:180,1,console:'])->group(function () {
    foreach ([
        'both:overview' => ['me', 'overview'],
        'both:staff' => ['staff', 'roles'],
        'both:audit' => ['audit'],
        'both:billing' => ['billing', 'ledger'],
        'platform:tenants' => ['tenants'],
        'both:devices' => ['devices', 'sims'],
        'platform:devices' => ['assignments'],
        'both:view_campaigns' => ['campaigns'],
        'both:reports' => ['messages', 'receipts', 'attempts', 'segment_results'],
    ] as $key => $pages) {
        foreach ($pages as $page) {
            Route::get("console/$page", [Admin::class, 'index'])->defaults('page', $page)->middleware(Access::class.':'.str_replace(':', ',', $key));
        }
    }
    foreach (['staff' => 'both,staff', 'roles' => 'both,staff', 'staff/{id}' => 'both,staff', 'tenants' => 'platform,tenants', 'tenants/{id}' => 'platform,tenants', 'adjust' => 'platform,billing', 'pricing' => 'platform,billing'] as $path => $guard) {
        Route::post("console/$path", [Admin::class, str_contains($path, '/') ? 'toggle' : $path])->middleware(Access::class.':'.$guard);
    }
});

use App\Http\Controllers\Gateway;

Route::post('console/devices', [Gateway::class, 'create'])->middleware(['auth', Access::class.':tenant,devices']);
Route::post('console/devices/{id}', [Gateway::class, 'control'])->middleware(['auth', Access::class.':both,devices'])->whereNumber('id');
Route::middleware(['auth', Access::class.':platform,devices'])->prefix('console')->group(function () {
    Route::post('assignments', [Gateway::class, 'assign']);
    Route::post('sims/{id}', [Gateway::class, 'policy'])->middleware(Access::class.':platform,billing');
});
use App\Http\Controllers\Campaigns;
use App\Http\Controllers\Contacts;

Route::middleware(['auth', Access::class.':tenant,contacts'])->prefix('console')->group(function () {
    foreach (['contacts', 'consents', 'suppressions', 'templates'] as $page) {
        Route::get($page, [Contacts::class, 'index'])->defaults('page', $page);
    }
    Route::post('contacts', [Contacts::class, 'save']);
    Route::post('import', [Contacts::class, 'upload'])->middleware('throttle:5,1,import:');
    Route::post('contacts/{id}', [Contacts::class, 'consent']);
    Route::post('templates', [Contacts::class, 'template']);
});
Route::middleware(['auth', Access::class.':tenant,campaigns'])->prefix('console')->group(function () {
    Route::get('senders', [Campaigns::class, 'senders']);
    Route::post('preview', [Campaigns::class, 'preview']);
    Route::post('campaigns', [Campaigns::class, 'create']);
    Route::post('campaigns/{series}/sends', [Campaigns::class, 'submit'])->whereNumber('series');
    Route::post('sends/{id}', [Campaigns::class, 'change'])->whereNumber('id');
    Route::post('campaigns/{id}', [Campaigns::class, 'change'])->whereNumber('id'); // Pre-series clients
    Route::post('messages/{id}/cancel', [Campaigns::class, 'cancel']);
});
Route::get('console/campaigns/{series}/sends', [Campaigns::class, 'sends'])->whereNumber('series')->middleware(['auth', Access::class.':both,view_campaigns']);
use App\Domain\Messaging\MessageState;
use App\Domain\Messaging\Simulation;
use App\Jobs\Deliver;

Route::middleware(['auth', Access::class.':platform,simulate', 'throttle:60,1,simulation:'])->prefix('console')->group(function () {
    Route::post('simulate/{id}', fn (Simulation $s, int $id) => $s->dispatch($id));
    Route::post('callback/{attempt}', function (Request $r, Simulation $s, string $attempt) {
        $state = $r->validate(['state' => 'required|in:sent,delivered,temporarily_failed,permanently_failed,unconfirmed'])['state'];

        return $s->callback($attempt, MessageState::from($state));
    })->whereUuid('attempt');
});
Route::middleware(['auth', Access::class.':tenant,tokens'])->prefix('console')->group(function () {
    Route::get('tokens', fn (Request $r) => $r->user()->tokens()->select('id', 'name', 'abilities', 'last_used_at', 'expires_at')->paginate(50));
    Route::post('tokens', function (Request $r) {
        $d = $r->validate(['name' => 'required|string|max:80', 'abilities' => 'required|array', 'abilities.*' => 'in:campaigns,reports,billing', 'days' => 'required|integer|between:1,90']);
        abort_if(array_diff($d['abilities'], Access::abilities($r->user())), 403);
        $token = $r->user()->createToken($d['name'], $d['abilities'], now()->addDays((int) $d['days']));
        Access::audit('token.created', $token->accessToken->id);

        return ['credential' => $token->plainTextToken];
    });
    Route::post('tokens/{id}', function (Request $r, int $id) {
        abort_unless($r->user()->tokens()->where('id', $id)->delete(), 404);
        Access::audit('token.revoked', $id);

        return ['ok' => true];
    });
});
Route::middleware(['auth', Access::class.':tenant,tokens'])->prefix('console')->group(function () {
    Route::get('hooks', fn (Request $r) => DB::table('hooks')->select('id', 'url', 'active')->where('tenant_id', $r->user()->tenant_id)->paginate(50));
    Route::get('deliveries', fn (Request $r) => DB::table('deliveries')->where('tenant_id', $r->user()->tenant_id)->orderByDesc('id')->paginate(50));
    Route::post('hooks', function (Request $r) {
        $t = $r->user()->tenant_id;
        $url = $r->validate(['url' => 'required|url:https|max:500'])['url'];
        abort_unless(Deliver::permitted($t, $url), 422, 'Endpoint requires operator approval');
        $secret = Str::random(64);
        $id = DB::table('hooks')->insertGetId(['tenant_id' => $t, 'url' => $url, 'secret' => encrypt($secret)]);
        Access::audit('hook.created', $id);

        return ['credential' => $secret];
    });
    Route::post('hooks/{id}', function (Request $r, int $id) {
        abort_unless(DB::table('hooks')->where('tenant_id', $r->user()->tenant_id)->where('id', $id)->update(['active' => false]), 404);
        Access::audit('hook.revoked', $id);

        return ['ok' => true];
    });
});
use App\Http\Controllers\Pilot;
use App\Http\Controllers\Reports;

Route::middleware(['auth', 'throttle:60,1,reports:'])->group(function () {
    Route::get('console/usage', [Reports::class, 'usage'])->middleware(Access::class.':both,reports');
    Route::get('console/invoices', [Reports::class, 'invoices'])->middleware(Access::class.':both,billing');
    Route::get('console/notifications', [Reports::class, 'notifications'])->middleware(Access::class.':both,reports');
});
Route::get('ready', [Reports::class, 'health'])->middleware('throttle:120,1,readiness:');
Route::middleware(['auth', Access::class.':tenant,staff'])->prefix('console')->group(function () {
    Route::get('settings', fn (Request $r) => DB::table('tenants')->where('id', $r->user()->tenant_id)->select('id', 'name', 'timezone', 'quiet_start', 'quiet_end')->paginate());
    Route::post('settings', function (Request $r) {
        $d = $r->validate(['timezone' => 'required|timezone', 'quiet_start' => 'required|integer|between:0,23', 'quiet_end' => 'required|integer|between:0,23']);
        DB::table('tenants')->where('id', $r->user()->tenant_id)->update($d);
        Access::audit('settings.updated');

        return ['ok' => true];
    });
});
Route::middleware(['auth', Access::class.':platform,devices'])->prefix('console')->group(function () {
    Route::get('releases', fn () => DB::table('releases')->orderByDesc('id')->paginate(50));
    Route::post('releases', function (Request $r) {
        abort_unless($r->user()->role === 'owner', 403);
        $d = $r->validate(['version' => 'required|string|max:50|unique:releases', 'sha256' => 'required|regex:/^[a-f0-9]{64}$/D', 'notes' => 'required|string|max:1024']);
        $id = DB::table('releases')->insertGetId($d);
        Access::audit('release.recorded', $id);

        return compact('id');
    });
    Route::get('pools', fn () => DB::table('sims')->whereNotNull('pool')->selectRaw('pool,count(*) as total,count(*) filter(where available and approved) as available_approved')->groupBy('pool')->orderBy('pool')->paginate(50));
});
Route::get('console/groups', fn (Request $r) => DB::table('contacts')->where('tenant_id', $r->user()->tenant_id)->whereNotNull('group_name')->where('group_name', '!=', '')->selectRaw('group_name,count(*) as contacts')->groupBy('group_name')->orderBy('group_name')->paginate(50))->middleware(['auth', Access::class.':tenant,contacts']);

Route::post('console/messages/{id}/pilot', [Pilot::class, 'enable'])
    ->middleware(['auth', Access::class.':tenant,approve'])->whereNumber('id');
Route::middleware(['auth', Access::class.':tenant,contacts'])->group(function () {
    Route::get('console/inbox', [Pilot::class, 'inbox']);
    Route::post('console/inbox/{id}', [Pilot::class, 'resolve'])->whereNumber('id');
});
Route::post('console/messages/{id}/retry', [Pilot::class, 'retry'])->middleware(['auth', Access::class.':tenant,approve'])->whereNumber('id');
