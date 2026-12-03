<?php

namespace App\Providers;

use App\Services\Gateway\ApisixAdapter;
use App\Services\Gateway\GatewayAdapterInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(GatewayAdapterInterface::class, ApisixAdapter::class);
    }

    public function boot(): void
    {
        Password::defaults(static fn () => Password::min(8));

        RateLimiter::for('api', static function (Request $request) {
            return Limit::perMinute(120)->by($request->user()?->getAuthIdentifier() ?: $request->ip());
        });
    }
}
