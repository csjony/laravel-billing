<?php

namespace App\Billing\Stripe;

use App\Billing\BillingException;
use App\Billing\ProviderUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Stripe's API over plain HTTPS. Returns every definite answer, including a refusal. When
 * there is none (a timeout, a server error, a rate limit) it throws ProviderUnavailable, and
 * the caller must send the same idempotency key again to find out what happened.
 */
final class StripeClient
{
    public function post(string $path, array $params, string $idempotencyKey): Response
    {
        return $this->send(fn (PendingRequest $http) => $http->withHeaders(['Idempotency-Key' => $idempotencyKey])->asForm()->post($path, $params), $path);
    }

    public function get(string $path, array $query = []): Response
    {
        return $this->send(fn (PendingRequest $http) => $http->get($path, $query), $path);
    }

    private function send(callable $request, string $path): Response
    {
        $secret = (string) config('billing.stripe.secret');
        if ($secret === '') {
            throw new BillingException('Payments are not configured.');
        }

        try {
            $response = $request(Http::baseUrl(config('billing.stripe.api_base'))
                ->withToken($secret)
                ->withHeaders(['Stripe-Version' => '2024-06-20'])
                ->connectTimeout(5)->timeout(20)
                ->retry(2, 200, fn ($e) => $e instanceof ConnectionException, throw: false));
        } catch (ConnectionException) {
            Log::warning('stripe.unreachable', ['path' => $path]);
            throw new ProviderUnavailable('The payment provider is unavailable. Please try again.');
        }
        // 409: a request with the same key is still running.
        if ($response->serverError() || in_array($response->status(), [409, 429], true)) {
            Log::warning('stripe.no_answer', ['path' => $path, 'status' => $response->status()]);
            throw new ProviderUnavailable('The payment provider is unavailable. Please try again.');
        }

        return $response;
    }
}
