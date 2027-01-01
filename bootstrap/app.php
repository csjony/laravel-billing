<?php

use App\Billing\BillingException;
use App\Billing\ProviderUnavailable;
use App\Http\Middleware\RequireApiKey;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Check the key before looking anything up, so a stranger can't tell which ids exist.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: RequireApiKey::class);
        // Rate limits count by the caller's address. Behind a proxy, name it here to trust its header.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : explode(',', $proxies));
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Broken business rules are the client's to fix, so they answer 422 with a clear message.
        $exceptions->render(fn (BillingException $e) => response()->json(['message' => $e->getMessage()], 422));
        // The caller can send the same request again; nothing is charged or refunded twice.
        $exceptions->render(fn (ProviderUnavailable $e) => response()->json(['message' => $e->getMessage()], 503, ['Retry-After' => 30]));
    })->create();
