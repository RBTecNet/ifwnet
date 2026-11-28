<?php

namespace App\Providers;

use App\NotaFiscal\Contracts\NfeGatewayContract;
use App\NotaFiscal\Gateways\SpedNfeGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(NfeGatewayContract::class, SpedNfeGateway::class);
    }

    public function boot(): void
    {
        RateLimiter::for('auth', fn (Request $r) => Limit::perMinute(5)->by($r->ip()));
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute((int) config('fiscal.requests_per_minute'))->by((string) $r->user()?->id));
    }
}
