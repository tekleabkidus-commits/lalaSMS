<?php

namespace App\Providers;

use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public function boot(): void
    {
        Horizon::auth(fn ($r) => $r->user()?->active && $r->user()->tenant_id === null && $r->user()->role === 'owner');
    }
}
