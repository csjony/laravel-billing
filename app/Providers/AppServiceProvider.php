<?php

namespace App\Providers;

use App\Billing\Collections\PaymentCollector;
use App\Billing\Collections\SimulatedCards;
use App\Billing\Payments\PaymentGateway;
use App\Billing\Payments\StripeGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, StripeGateway::class);
        // Recurring charges go through this interface. The demo and the tests use a simulated
        // card network; a Stripe off-session adapter would take its place in production.
        $this->app->bind(PaymentCollector::class, SimulatedCards::class);
    }

    public function boot(): void
    {
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(600)->by($request->ip()));
    }
}
