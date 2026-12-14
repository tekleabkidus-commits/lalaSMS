<?php

use App\Domain\Messaging\MessageState;
use App\Domain\Messaging\Simulation;
use App\Jobs\Deliver;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('lala:owner {email}', function () {
    $email = strtolower($this->argument('email'));
    $password = $this->secret('Owner password (at least 14 characters)');
    validator(compact('email', 'password'), ['email' => 'required|email|unique:users', 'password' => 'required|string|min:14|max:72'])->validate();
    User::forceCreate(['name' => 'Platform Owner', 'role' => 'owner', 'email' => $email, 'password' => $password]);
    $this->info('Platform owner created.');
});
// Cloud deploy commands cannot answer the interactive lala:owner prompt.
// Never reset an existing account or grant more privileges on a redeploy.
Artisan::command('lala:bootstrap-owner', function () {
    return DB::transaction(function () {
        DB::statement('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
        if (User::whereNull('tenant_id')->where('role', 'owner')->exists()) {
            $this->info('Platform owner already exists. No accounts changed.');

            return 0;
        }

        $email = strtolower(trim((string) config('lala.bootstrap_email')));
        $password = config('lala.bootstrap_password');
        if (validator(compact('email', 'password'), [
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:14', 'max:72'],
        ])->fails() || strlen($password) > 72) {
            $this->error('Set LALA_BOOTSTRAP_EMAIL to an unused email and LALA_BOOTSTRAP_PASSWORD to a secret of at least 14 characters and at most 72 bytes.');

            return 1;
        }

        User::forceCreate(['name' => 'Platform Owner', 'role' => 'owner', 'email' => $email, 'password' => $password]);
        $this->info('Platform owner created. Remove both LALA_BOOTSTRAP variables and redeploy.');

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
