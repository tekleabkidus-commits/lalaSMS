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
Route::post('login', function (Request $r) {
    $data = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
    abort_unless(Auth::attempt($data + ['active' => true]), 401);
    $r->session()->regenerate();
    Access::audit('login');

    return ['token' => csrf_token()];
})->middleware('throttle:6,1');
Route::post('logout', function (Request $r) {
    Auth::logout();
    $r->session()->invalidate();
    $r->session()->regenerateToken();

    return ['token' => csrf_token()];
});
Route::get('reset/{token}', fn (string $token) => redirect('/?'.http_build_query(['token' => $token, 'email' => request('email')])))->name('password.reset');
Route::post('forgot', function (Request $r) {
    Password::sendResetLink($r->validate(['email' => 'required|email']));

    return ['ok' => true];
})->middleware('throttle:3,1');
Route::post('reset', function (Request $r) {
    $status = Password::reset($r->validate(['email' => 'required|email', 'token' => 'required|string', 'password' => 'required|string|min:14|max:72|confirmed']), function ($user, $password) {
        $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();
    });
    abort_unless($status === Password::PASSWORD_RESET, 422);

    return ['ok' => true];
})->middleware('throttle:4,1');
Route::middleware(['auth', 'throttle:180,1'])->group(function () {
    foreach ([
        'both:overview' => ['me', 'overview'],
        'both:staff' => ['staff', 'roles'],
        'both:audit' => ['audit'],
        'both:billing' => ['billing', 'ledger'],
        'platform:tenants' => ['tenants'],
        'platform:devices' => ['devices', 'sims', 'assignments'],
        'both:reports' => ['messages', 'campaigns', 'receipts'],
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

Route::middleware(['auth', Access::class.':platform,devices'])->prefix('console')->group(function () {
    Route::post('devices', [Gateway::class, 'create']);
    Route::post('devices/{id}', [Gateway::class, 'control']);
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
    Route::post('import', [Contacts::class, 'upload'])->middleware('throttle:5,1');
    Route::post('contacts/{id}', [Contacts::class, 'consent']);
    Route::post('templates', [Contacts::class, 'template']);
});
Route::middleware(['auth', Access::class.':tenant,campaigns'])->prefix('console')->group(function () {
    Route::get('senders', [Campaigns::class, 'senders']);
    Route::post('preview', [Campaigns::class, 'preview']);
    Route::post('campaigns', [Campaigns::class, 'submit']);
    Route::post('campaigns/{id}', [Campaigns::class, 'change']);
    Route::post('messages/{id}/cancel', [Campaigns::class, 'cancel']);
});
use App\Domain\Messaging\MessageState;
use App\Domain\Messaging\Simulation;

Route::middleware(['auth', Access::class.':platform,simulate', 'throttle:60,1'])->prefix('console')->group(function () {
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
