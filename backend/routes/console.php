<?php

use App\Domain\Messaging\MessageState;
use App\Domain\Messaging\Simulation;
use App\Jobs\Deliver;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('lala:check', function () {
    // Run outside HTTP middleware so a broken cache cannot hide the other results.
    $maintenance = config('app.maintenance.driver') === 'cache'
        ? config('app.maintenance.store') : config('app.maintenance.driver');
    $checks = [
        'Database ('.config('database.default').')' => fn () => (bool) DB::selectOne('select 1 as value')->value,
        'Sessions ('.config('session.driver').')' => fn () => session()->getHandler()->read(Str::random(40)) !== false,
        'Maintenance off ('.$maintenance.')' => fn () => ! app()->isDownForMaintenance(),
        'Rate limits ('.config('cache.limiter').')' => function () {
            $key = 'lala:check:'.Str::uuid();
            $hits = RateLimiter::hit($key, 30);
            RateLimiter::clear($key);

            return $hits === 1;
        },
        'Redis' => fn () => (bool) Redis::connection()->ping(),
    ];
    $failed = false;
    foreach ($checks as $label => $check) {
        $start = hrtime(true);
        $reason = '';
        try {
            $ok = $check();
        } catch (Throwable $e) {
            $ok = false;
            // Only print known categories. Raw exceptions can contain connection secrets.
            $message = strtolower($e->getMessage());
            $reason = match (true) {
                Str::contains($message, ['getaddrinfo', 'could not translate host', 'name resolution']) => ' - DNS lookup failed',
                Str::contains($message, ['wrongpass', 'noauth', 'authentication failed']) => ' - authentication failed',
                Str::contains($message, ['certificate verify failed', 'failed to enable crypto', 'ssl operation failed']) => ' - TLS failed',
                str_contains($message, 'connection refused') => ' - connection refused',
                Str::contains($message, ['timed out', 'timeout expired']) => ' - timed out',
                str_contains($message, 'read error') => ' - read failed',
                default => '',
            };
        }
        $this->line(sprintf('%s %s (%d ms)%s', $ok ? 'OK' : 'FAIL', $label, (hrtime(true) - $start) / 1e6, $reason));
        $failed = $failed || ! $ok;
    }

    return $failed ? 1 : 0;
})->purpose('Check the console and Redis connections without signing in or sending messages');

Artisan::command('lala:owner {email}', function () {
    $email = strtolower($this->argument('email'));
    $password = $this->secret('Owner password (at least 14 characters)');
    validator(compact('email', 'password'), ['email' => 'required|email|unique:users', 'password' => 'required|string|min:14|max:72'])->validate();
    User::forceCreate(['name' => 'Platform Owner', 'role' => 'owner', 'email' => $email, 'password' => $password]);
    $this->info('Platform owner created.');
});
// Cloud deploy commands cannot answer the interactive lala:owner prompt.
// A normal redeploy must never change an existing owner's credentials.
Artisan::command('lala:bootstrap-owner {--rotate-password : Replace only the matching initial owner password and revoke prior access}', function () {
    return DB::transaction(function () {
        DB::statement('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
        $owners = User::whereNull('tenant_id')->where('role', 'owner')->limit(2)->get();
        if ($owners->isNotEmpty() && ! $this->option('rotate-password')) {
            $this->info('Platform owner already exists. No accounts changed.');

            return 0;
        }

        $email = strtolower(trim((string) config('lala.bootstrap_email')));
        $password = config('lala.bootstrap_password');
        $owner = $owners->first();
        if ($owner && ($owners->count() !== 1 || ! $owner->active || $owner->email !== $email)) {
            $this->error('Rotation requires the exact email of the single active platform owner. No accounts changed.');

            return 1;
        }

        if (validator(compact('email', 'password'), [
            'email' => $owner ? ['required', 'email'] : ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:14', 'max:72'],
        ])->fails() || strlen($password) > 72) {
            $this->error('Set LALA_BOOTSTRAP_EMAIL to an unused email and LALA_BOOTSTRAP_PASSWORD to a secret of at least 14 characters and at most 72 bytes.');

            return 1;
        }

        if (! $owner) {
            User::forceCreate(['name' => 'Platform Owner', 'role' => 'owner', 'email' => $email, 'password' => $password]);
            $this->info('Platform owner created. Remove both LALA_BOOTSTRAP variables and redeploy.');
        } elseif (Hash::check($password, $owner->password)) {
            $this->info('The supplied password is already in use. No accounts changed.');
        } else {
            $owner->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            $owner->tokens()->delete();
            DB::table('sessions')->where('user_id', $owner->id)->delete();
            DB::table('password_reset_tokens')->where('email', $owner->email)->delete();
            $this->info('Platform owner password rotated. Remove both LALA_BOOTSTRAP variables and the rotation command.');
        }

        return 0;
    });
})->purpose('Create the first platform owner from temporary deployment settings');

Schedule::command('horizon:snapshot')->everyFiveMinutes();
Schedule::call(function () {
    DB::table('campaigns')->where('status', 'scheduled')->where('scheduled_at', '<=', now())->update(['status' => 'active']);
    $service = app(Simulation::class);
    foreach (DB::table('attempts')->where('state', 'dispatching')->where('updated_at', '<', now()->subMinutes(5))->pluck('id') as $id) {
        $service->callback($id, MessageState::Unknown, true);
    }
})->name('reconcile')->everyMinute()->withoutOverlapping();
Schedule::call(function () {
    foreach (DB::table('deliveries')->whereNull('sent_at')->where('tries', '<', 6)->whereRaw('next_try <= CURRENT_TIMESTAMP')->orderBy('next_try')->limit(500)->pluck('id') as $id) {
        Deliver::dispatch($id);
    }
})->name('delivery-outbox')->everyMinute()->withoutOverlapping();
