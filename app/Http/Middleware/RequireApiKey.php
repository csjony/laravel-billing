<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Server-to-server auth: "Authorization: Bearer <BILLING_API_KEY>", compared in constant time. */
class RequireApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('billing.api_key');
        if ($expected === '') {
            return response()->json(['message' => 'The billing API key is not configured.'], 503);
        }

        $given = (string) $request->bearerToken();
        if (! hash_equals($expected, $given)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return $next($request);
    }
}
