# laravel-billing

A subscription billing API in Laravel 13 and PostgreSQL: plans, subscriptions, prorated upgrades, scheduled downgrades, renewals, invoices with tax, and card payments through Stripe with signed, idempotent webhooks.

> Portfolio project, built with AI-assisted engineering. Use Stripe **test mode** keys only.

## Demo

**[Open the live app](https://billing-demo-65fx.onrender.com/)**: runs on a free server that sleeps when idle, so the first visit can take about a minute. The data is made up and resets when it restarts.

**[See it working](https://csjony.github.io/laravel-billing/)**: screenshots taken by CI from the running app.

![A prorated upgrade invoice](https://csjony.github.io/laravel-billing/shots/upgrade.png)

With `BILLING_DEMO=true` the app serves a small billing portal at `/` (plain JavaScript in `public/app`, using the same API) and `php artisan billing:demo` loads four made-up customers with some billing history at every start. The demo's API key is handed to the portal, since its data is made up; card payments stay off unless Stripe test keys are set.

## What it shows

- **Billing rules in one place.** `app/Billing/SubscriptionService.php` holds the domain logic; controllers only validate input and shape output. Broken rules throw `BillingException`, which the API returns as 422 with a readable message.
- **Money as integers.** Every amount is in cents. Tax is in basis points and rounded half up, so totals never drift.
- **Periods that don't drift.** Each subscription keeps a billing anchor: a plan started on Jan 31 renews on Feb 28, then Mar 31, not Mar 28.
- **Proration.** Upgrades apply now: a credit for unused time on the old plan and a charge for the same time on the new one. Downgrades and monthly-to-yearly switches wait for renewal, so customers keep what they paid for.
- **Safe renewals.** `php artisan billing:renew` (scheduled every 15 minutes) locks each subscription row, applies scheduled cancellations and plan changes, catches up on missed periods, and invoices each period exactly once (a unique index backs this up). It also marks subscriptions with overdue invoices as past due.
- **Stripe without double charges.** Paying an invoice creates a PaymentIntent with an idempotency key tied to the invoice and amount, so retries never charge twice. The client secret goes to Stripe.js on the customer's page; no card data touches this server.
- **Webhooks done properly.** The `Stripe-Signature` header is checked with HMAC-SHA256 and a 5-minute replay window. Each event is recorded and applied in one transaction, keyed by event id, so Stripe's retries are processed once. An amount or currency that doesn't match the invoice is logged and never marks it paid.
- **Tests.** 34 PHPUnit tests on a real PostgreSQL database: billing periods, tax rounding, the full subscription lifecycle with time travel, the Stripe request (faked HTTP), and every webhook path. Pint keeps the style consistent; CI runs both and builds the Docker image.

## API

All routes except the webhook need `Authorization: Bearer <BILLING_API_KEY>`.

| Method | Path | What it does |
|---|---|---|
| GET | `/api/plans` | Active plans, cheapest first |
| GET | `/api/customers` | Customers with their subscriptions, paginated |
| POST | `/api/customers` | Create a customer (`name`, `email`) |
| GET | `/api/customers/{id}` | One customer |
| GET | `/api/customers/{id}/invoices` | The customer's invoices, newest first, paginated |
| POST | `/api/customers/{id}/subscriptions` | Subscribe to a plan (`plan` code) and invoice the first period |
| GET | `/api/subscriptions/{id}` | One subscription, with any scheduled plan |
| POST | `/api/subscriptions/{id}/change-plan` | Upgrade now with proration, or schedule a downgrade |
| POST | `/api/subscriptions/{id}/cancel` | Cancel at period end (default) or now (`at_period_end: false`, voids open invoices) |
| POST | `/api/subscriptions/{id}/resume` | Undo a cancellation set for period end |
| GET | `/api/invoices/{id}` | One invoice with its lines |
| POST | `/api/invoices/{id}/pay` | Create a Stripe PaymentIntent and return its client secret |
| POST | `/api/webhooks/stripe` | Stripe events: `payment_intent.succeeded`, `payment_intent.payment_failed` |

Example:

```bash
curl -s localhost:8000/api/customers -H "Authorization: Bearer $BILLING_API_KEY" \
  -H 'Content-Type: application/json' -d '{"name":"Acme","email":"billing@acme.test"}'
curl -s localhost:8000/api/customers/1/subscriptions -H "Authorization: Bearer $BILLING_API_KEY" \
  -H 'Content-Type: application/json' -d '{"plan":"pro-monthly"}'
```

## Run it

Needs PHP 8.3, Composer and PostgreSQL.

```bash
composer install
cp .env.example .env && php artisan key:generate
# set DB_* and BILLING_API_KEY in .env
php artisan migrate --seed      # adds three sample plans
php artisan serve
php artisan schedule:work       # in another terminal, runs renewals
```

Tests use a `billing_test` database (see `phpunit.xml`):

```bash
createdb billing_test
php artisan test
```

With Docker:

```bash
APP_KEY=$(php artisan key:generate --show) BILLING_API_KEY=change-me docker compose up --build
```

### Stripe test mode

Put an `sk_test_...` key in `STRIPE_SECRET`. Forward webhooks with the Stripe CLI and copy the `whsec_...` it prints into `STRIPE_WEBHOOK_SECRET`:

```bash
stripe listen --forward-to localhost:8000/api/webhooks/stripe
```

## Layout

```
app/Billing/                  domain: periods, invoices, subscriptions
app/Billing/Payments/         payment gateway interface and the Stripe implementation
app/Billing/Webhooks/         signature check and event handling
app/Http/Controllers/Api/     thin controllers
app/Console/Commands/         billing:renew
database/migrations/          schema with the constraints the rules rely on
tests/                        unit and feature tests
```

## Not included

Dunning emails and automatic retries, refunds and credit notes, multiple currencies per customer, and tax by country. The structure leaves room for each: they'd be new services next to the existing ones.
