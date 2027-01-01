<?php

namespace App\Http\Controllers\Api;

use App\Billing\Webhooks\InvalidSignature;
use App\Billing\Webhooks\StripeEventHandler;
use App\Billing\Webhooks\StripeSignature;
use App\Http\Controllers\Controller;
use App\Models\WebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, StripeEventHandler $handler)
    {
        $secret = (string) config('billing.stripe.webhook_secret');
        $payload = $request->getContent();
        // An empty secret is a key anyone can sign with.
        if ($secret === '') {
            return response()->json(['message' => 'The webhook secret is not configured.'], 503);
        }

        try {
            StripeSignature::verify(
                $payload,
                $request->header('Stripe-Signature'),
                $secret,
                (int) config('billing.stripe.webhook_tolerance'),
                time(),
            );
        } catch (InvalidSignature $e) {
            Log::warning('stripe.webhook_rejected', ['reason' => $e->getMessage()]);

            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        $event = json_decode($payload, true);
        if (! is_array($event) || ! isset($event['id'], $event['type'])) {
            return response()->json(['message' => 'Invalid payload.'], 400);
        }

        // Recording the event and applying it happen in one transaction. If applying fails,
        // nothing is recorded and Stripe's retry gets another chance. A duplicate delivery
        // waits on the unique index, then finds the event already recorded.
        $outcome = DB::transaction(function () use ($event, $handler) {
            $inserted = WebhookEvent::query()->insertOrIgnore([
                'provider' => 'stripe',
                'event_id' => $event['id'],
                'type' => $event['type'],
                'outcome' => 'processing',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                return 'duplicate';
            }

            $outcome = $handler->handle($event);
            WebhookEvent::where('provider', 'stripe')->where('event_id', $event['id'])->update(['outcome' => $outcome]);

            return $outcome;
        }, 3);

        Log::info('stripe.webhook', ['event_id' => $event['id'], 'type' => $event['type'], 'outcome' => $outcome]);

        return response()->json(['received' => true, 'outcome' => $outcome]);
    }
}
