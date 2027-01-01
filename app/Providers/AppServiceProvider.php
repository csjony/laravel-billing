<?php

namespace App\Providers;

use App\Billing\Collections\PaymentCollector;
use App\Billing\Collections\SimulatedCards;
use App\Billing\Collections\StripeCards;
use App\Billing\Payments\PaymentGateway;
use App\Billing\Payments\StripeGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, StripeGateway::class);
        $this->app->bind(PaymentCollector::class, function ($app) {
            if (config('billing.collector') !== 'simulated') {
                return $app->make(StripeCards::class);
            }
            if ($app->isProduction() && ! config('billing.demo')) {
                throw new LogicException('The simulated card network cannot collect real invoices.');
            }

            return new SimulatedCards;
        });
    }

    public function boot(): void
    {
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(600)->by($request->ip()));
    }
}
