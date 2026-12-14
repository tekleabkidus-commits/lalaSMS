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
