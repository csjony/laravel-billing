<?php

return [
    // The public demo: made-up customers loaded at start (billing:demo) and a web app at /.
    'demo' => (bool) env('BILLING_DEMO', false),

    // Server-to-server API key. Clients send it as "Authorization: Bearer <key>".
    'api_key' => env('BILLING_API_KEY'),

    // Tax in basis points (2000 = 20%). Applied to each invoice subtotal.
    'tax_rate_bps' => (int) env('BILLING_TAX_RATE_BPS', 0),

    // Days a customer has to pay an invoice.
    'payment_terms_days' => (int) env('BILLING_PAYMENT_TERMS_DAYS', 7),

    // Days between payment retries after a failed charge. After the last one the invoice is
    // written off and the subscription canceled.
    'retry_days' => [3, 5, 7],

    // Charge new invoices from the card on file as soon as they're created. Off by default,
    // since without a card collector invoices are paid through Stripe.js (POST /invoices/{id}/pay).
    'auto_collect' => (bool) env('BILLING_AUTO_COLLECT', env('BILLING_DEMO', false)),

    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        // Webhooks older than this many seconds are rejected (replay protection).
        'webhook_tolerance' => (int) env('STRIPE_WEBHOOK_TOLERANCE', 300),
        'api_base' => env('STRIPE_API_BASE', 'https://api.stripe.com/v1'),
    ],
];
