<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('lala:owner {email}', function () {
    $email = strtolower($this->argument('email'));
    $password = $this->secret('Owner password (at least 14 characters)');
    validator(compact('email', 'password'), ['email' => 'required|email|unique:users', 'password' => 'required|string|min:14|max:72'])->validate();
    User::forceCreate(['name' => 'Platform Owner', 'role' => 'owner', 'email' => $email, 'password' => $password]);
    $this->info('Platform owner created.');
});
Schedule::command('horizon:snapshot')->everyFiveMinutes();
