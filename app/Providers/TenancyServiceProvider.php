<?php

namespace App\Providers;

use App\Tenancy\TenantQueue;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        TenantQueue::register();
    }
}
