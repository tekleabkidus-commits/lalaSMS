<?php

use App\Access;
use App\Http\Controllers\Groups;
use App\Http\Controllers\Owner;
use App\Http\Controllers\Phones;
use App\Http\Controllers\Register;
use App\Http\Controllers\Reports;
use App\Http\Controllers\Security;
use App\Http\Controllers\Sends;
use App\Http\Controllers\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

// Sent from here and not as a plain file: the host dates every file 1980 and browsers would then keep an old page for years.
Route::get('/', fn () => is_file(public_path('console.html'))
    ? response(file_get_contents(public_path('console.html')))->header('Cache-Control', 'no-store')
    : response()->json(['service' => 'LalaSMS']));
Route::get('csrf', fn () => ['token' => csrf_token()]);
// The Android app, for opening on the phone itself.
Route::get('app', fn () => is_file(public_path('lalasms.apk'))
    ? response()->download(public_path('lalasms.apk'), 'LalaSMS.apk', ['Content-Type' => 'application/vnd.android.package-archive', 'Cache-Control' => 'no-store'])
    : abort(404, 'The app file is not on this server yet.'));
Route::get('ready', function () {
    $database = rescue(fn () => (bool) DB::selectOne('select 1 as value')->value, false, report: false);

    return response()->json(compact('database'), $database ? 200 : 503)->header('Cache-Control', 'no-store');
})->middleware('throttle:120,1,readiness:');

Route::post('login', [Security::class, 'login'])->middleware('throttle:6,1,login:');
Route::post('register', [Register::class, 'create'])->middleware('throttle:10,1,register:');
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
    $status = Password::reset($r->validate(['email' => 'required|email', 'token' => 'required|string', 'password' => 'required|string|min:10|max:72|confirmed']), function ($user, $password) {
        $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
    });
    abort_unless($status === Password::PASSWORD_RESET, 422, 'This link has expired. Ask for a new one.');

    return ['ok' => true];
})->middleware('throttle:4,1,reset:');

Route::prefix('console')->middleware(['auth', 'throttle:300,1,console:'])->group(function () {
    Route::middleware(Access::class.':any')->group(function () {
        Route::get('me', [Team::class, 'me']);
        Route::post('security', [Security::class, 'manage'])->middleware('throttle:10,1,security:');
        Route::post('password', [Team::class, 'password'])->middleware('throttle:10,1,password:');
    });

    // Back from a tenant's account to the platform owner's own.
    Route::post('leave', [Owner::class, 'leave']);

    Route::middleware(Access::class.':view')->group(function () {
        Route::get('home', [Sends::class, 'home']);
        Route::get('phones', [Phones::class, 'index']);
        Route::get('reports', Reports::class);
        Route::get('sends/{id}', [Sends::class, 'show']);
        Route::get('sends/{id}/numbers', [Sends::class, 'numbers']);
        Route::get('sends/{id}/export', [Sends::class, 'export']);
    });

    Route::middleware(Access::class.':send')->group(function () {
        Route::post('sends', [Sends::class, 'create']);
        Route::post('sends/{id}', [Sends::class, 'change']);
        Route::post('measure', [Sends::class, 'measure']);
        Route::post('saved', [Team::class, 'save']);
        Route::post('saved/{id}', [Team::class, 'forget']);
    });

    Route::middleware(Access::class.':lists')->group(function () {
        Route::get('saved', [Team::class, 'saved']);
        Route::get('groups', [Groups::class, 'index']);
        Route::post('groups', [Groups::class, 'create']);
        Route::get('groups/{id}', [Groups::class, 'show']);
        Route::get('groups/{id}/export', [Groups::class, 'export']);
        Route::post('groups/{id}', [Groups::class, 'change']);
        Route::post('numbers/check', [Groups::class, 'check']);
        Route::get('blocked', [Groups::class, 'blocked']);
        Route::post('blocked', [Groups::class, 'block']);
        Route::post('blocked/{id}', [Groups::class, 'unblock']);
    });

    Route::middleware(Access::class.':manage')->group(function () {
        Route::get('phone-login', [Phones::class, 'login']);
        Route::post('phone-login', [Phones::class, 'renew']);
        Route::post('phones/{id}', [Phones::class, 'change']);
        Route::post('sims/{id}', [Phones::class, 'sim']);
        Route::get('people', [Team::class, 'people']);
        Route::post('people', [Team::class, 'invite']);
        Route::post('people/{id}', [Team::class, 'person']);
        Route::post('quiet', [Team::class, 'quiet']);
    });

    Route::middleware(Access::class.':tenants')->group(function () {
        Route::get('tenants', [Team::class, 'tenants']);
        Route::post('tenants', [Team::class, 'tenant']);
        Route::post('tenants/{id}', [Team::class, 'toggle']);
        Route::post('tenants/{id}/open', [Owner::class, 'open']);
        Route::get('owner/reports', Reports::class);
        Route::get('owner/messages', [Owner::class, 'messages']);
        Route::get('owner/problems', [Owner::class, 'problems']);
        Route::get('registration', [Register::class, 'show']);
        Route::post('registration', [Register::class, 'change']);
    });
});
