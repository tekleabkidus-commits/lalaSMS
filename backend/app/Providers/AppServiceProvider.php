<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::pattern('id', '[0-9]{1,18}');
        ResetPassword::createUrlUsing(fn ($user, $token) => rtrim(config('app.url'), '/').'/?'.http_build_query(['email' => $user->email, 'token' => $token]));
    }
}
