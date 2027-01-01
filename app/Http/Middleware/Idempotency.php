<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a caller retry a POST safely. With an "Idempotency-Key" header the first answer is kept
 * for a day and returned again for the same key, so a refund whose response got lost isn't made
 * twice. The key belongs to one request: using it for another is an error.
 */
class Idempotency
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->header('Idempotency-Key');
        if ($key === '' || ! $request->isMethod('POST')) {
            return $next($request);
        }
        if (strlen($key) > 200) {
            return response()->json(['message' => 'The idempotency key is too long.'], 422);
        }

        $hash = hash('sha256', $request->path()."\n".$request->getContent());
        $first = DB::table('idempotency_keys')->insertOrIgnore(['key' => $key, 'request_hash' => $hash, 'created_at' => now()]);
        if ($first === 0) {
            $seen = DB::table('idempotency_keys')->where('key', $key)->first();

            return match (true) {
                $seen === null, $seen->status === null && $seen->request_hash === $hash => response()->json(['message' => 'The first request with this key has not finished.'], 409),
                $seen->request_hash !== $hash => response()->json(['message' => 'This idempotency key was used for a different request.'], 422),
                default => response($seen->body, $seen->status, ['Content-Type' => 'application/json', 'Idempotent-Replayed' => 'true']),
            };
        }

        $response = $next($request);
        $row = DB::table('idempotency_keys')->where('key', $key);
        // A server error or a rate limit is not an answer worth keeping.
        $response->getStatusCode() >= 500 || $response->getStatusCode() === 429
            ? $row->delete()
            : $row->update(['status' => $response->getStatusCode(), 'body' => $response->getContent()]);

        return $response;
    }
}
