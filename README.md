<div align="center">

# Billing portal

**Subscription billing in Laravel and PostgreSQL: trials, per-seat plans, proration, invoices with tax, failed-payment retries, refunds and MRR.**

<p><a href="https://csjony.github.io/laravel-billing/app/"><img alt="Open the console" src="https://img.shields.io/badge/Console-open%20now-4f46e5?style=for-the-badge"></a>
<a href="https://billing-demo-65fx.onrender.com/app/"><img alt="Live server" src="https://img.shields.io/badge/Live%20server-may%20take%20a%20minute%20to%20wake-1e293b?style=for-the-badge"></a>
<a href="https://csjony.github.io/laravel-billing/"><img alt="Tour" src="https://img.shields.io/badge/Tour-screenshots-475569?style=for-the-badge"></a></p>

<sub>The console link opens at once with data recorded from the real server in CI. The live server saves changes too; it sleeps when idle, so its first visit can take up to a minute.</sub>

<p><a href="https://github.com/csjony/laravel-billing/actions/workflows/ci.yml"><img alt="CI" src="https://github.com/csjony/laravel-billing/actions/workflows/ci.yml/badge.svg"></a>
<a href="https://github.com/csjony/laravel-billing/actions/workflows/pages.yml"><img alt="Demo site build" src="https://github.com/csjony/laravel-billing/actions/workflows/pages.yml/badge.svg"></a><br>
<img alt="PHP 8.3+" src="https://img.shields.io/badge/PHP%208.3%2B-777BB4?style=flat-square&logo=php&logoColor=white">
<img alt="Laravel 13" src="https://img.shields.io/badge/Laravel%2013-FF2D20?style=flat-square&logo=laravel&logoColor=white">
<img alt="PostgreSQL" src="https://img.shields.io/badge/PostgreSQL-4169E1?style=flat-square&logo=postgresql&logoColor=white">
<img alt="Stripe" src="https://img.shields.io/badge/Stripe-635BFF?style=flat-square&logo=stripe&logoColor=white">
<img alt="PHPUnit" src="https://img.shields.io/badge/PHPUnit-3C9CD7?style=flat-square">
<img alt="license MIT" src="https://img.shields.io/badge/license%20MIT-64748b?style=flat-square"></p>

</div>

> Portfolio project, built with AI-assisted engineering. The demo company, Lumen Notes, and its customers are made up. Use Stripe **test mode** keys only.

![Billing portal walkthrough: revenue overview, customers, plans, invoices and recovered payments](docs/walkthrough.gif)

The live app runs on a free server that sleeps when idle, so the first visit can take about a minute; the data is made up and resets when it restarts. The demo site opens instantly: screenshots CI takes of the running app on every push.

## For reviewers

**What it shows, in 30 seconds**

- Billing logic that's easy to get wrong: prorated upgrades and seat changes, renewals, coupons and tax, each in a database transaction.
- Dunning: failed payments retried on a schedule, with the subscription marked past due and recovered.
- Stripe integration done safely: PaymentIntents, webhook signature checks with a time tolerance, and idempotent event handling.
- MRR, churn and revenue movements rebuilt from an event log, with feature tests for each lifecycle path.

**Code worth reading**

| File | Why |
| --- | --- |
| [`app/Billing/SubscriptionService.php`](app/Billing/SubscriptionService.php#L120) | `changePlan`: prorated upgrades now, downgrades at renewal |
| [`app/Billing/Collections/DunningService.php`](app/Billing/Collections/DunningService.php) | Failed-payment retries and recovery |
| [`app/Billing/Webhooks/StripeSignature.php`](app/Billing/Webhooks/StripeSignature.php) | Webhook signature verification with replay protection |
| [`app/Billing/InvoiceGenerator.php`](app/Billing/InvoiceGenerator.php) | Invoice lines, discounts and tax |
| [`app/Billing/Metrics.php`](app/Billing/Metrics.php) | MRR and churn computed from subscription events |
| [`tests/Feature/SubscriptionLifecycleTest.php`](tests/Feature/SubscriptionLifecycleTest.php) | The subscription lifecycle, step by step |

## Demo

**[Open the live app](https://billing-demo-65fx.onrender.com/)**: a billing console for Lumen Notes, a made-up team notes app, with 14 months of customers. It runs on a free server that sleeps when idle, so the first visit can take about a minute. It resets when it restarts.

**[See it working](https://csjony.github.io/laravel-billing/)**: screenshots taken by CI from the running app.

![The billing overview](https://csjony.github.io/laravel-billing/shots/overview.png)

Things to try in the live app:

- **Recover a failed payment.** Open a customer under *Past due*, choose *Update card*, pick the card that works, then open the failed invoice and *Charge card now*.
- **Add seats mid-period.** Open a Team customer and change their seats: you get a prorated invoice for the time left, charged straight away.
- **Sign up a customer with a bad card.** *New customer* lets you pick one of the simulated cards: one is declined twice and then works, one is always declined. Watch the retries on *Invoices*.
- **Read the revenue.** *Revenue* shows new, expansion, reactivation, contraction and churn for every month, rebuilt from the event log.

## What it shows

- **Billing rules in one place.** `app/Billing/SubscriptionService.php` holds the subscription rules; controllers only validate input and shape output. A broken rule throws `BillingException`, which the API returns as 422 with a readable message.
- **Money as integers.** Every amount is in cents. Tax is in basis points and rounded half up, so totals never drift.
- **Periods that don't drift.** Each subscription keeps a billing anchor: a plan started on Jan 31 renews on Feb 28, then Mar 31, not Mar 28.
- **Proration.** Upgrades and added seats apply now, with an invoice for the time left in the period. Downgrades, fewer seats and monthly-to-yearly switches wait for the renewal, so customers keep what they paid for.
- **Trials and coupons.** A plan can start with a free trial that turns into the first invoice when it ends; a customer coming back doesn't get a second one. Coupons take a percentage or an amount off once, for some months, or for good, with a redemption limit that holds under concurrent sign-ups.
- **Failed payments.** New invoices are charged from the card on file. A decline puts the subscription past due and schedules retries after 3, 5 and 7 days (`config/billing.php`). A later payment brings it back to active; after the last failed try the invoice is written off and the subscription ends as involuntary churn.
- **Refunds.** Full or partial refunds of a paid invoice, each a numbered credit note with a reason, never more than what's left to refund.
- **MRR from an event log.** Every change to a subscription writes an event with its MRR before and after. MRR on any day is the sum of the changes up to then, so the monthly movements (new, expansion, reactivation, contraction, churn), churn rates and trial conversion all come from the same records (`app/Billing/Metrics.php`).
- **Safe renewals.** `php artisan billing:renew` (scheduled every 15 minutes) locks each subscription row, converts finished trials, applies scheduled cancellations, plan and seat changes, ends expired discounts, catches up on missed periods, and invoices each period exactly once (a unique index backs this up). Then it charges new invoices and retries the ones that are due.
- **Stripe without double charges.** Paying an invoice through Stripe creates a PaymentIntent with an idempotency key tied to the invoice and amount, so retries never charge twice. No card data touches this server.
- **Webhooks done properly.** The `Stripe-Signature` header is checked with HMAC-SHA256 and a 5-minute replay window. Each event is recorded and applied in one transaction, keyed by event id, so Stripe's retries are processed once. An amount or currency that doesn't match the invoice is logged and never marks it paid.
- **A demo that obeys the rules.** `app/Billing/Demo/DemoBuilder.php` simulates 14 months day by day (sign-ups, trials, upgrades, seats, coupons, declines, refunds, cancellations, comebacks) through the real services, in an in-memory SQLite database, then copies the result to PostgreSQL in batches. A test checks every invoice and every MRR figure in that history.
- **Tests.** 49 PHPUnit tests on a real PostgreSQL database: billing periods, tax rounding, the subscription lifecycle with time travel, trials, seats, coupons, retries and write-offs, refunds, MRR movements, the Stripe request (faked HTTP), every webhook path, and the consistency of the simulated history. Pint keeps the style consistent; CI runs both and builds the Docker image.

```mermaid
flowchart LR
  API[REST API] --> S[SubscriptionService]
  R[billing:renew] --> S
  S --> I[InvoiceGenerator]
  S --> E[(subscription_events)]
  R --> D[DunningService]
  D --> C[PaymentCollector]
  D --> S
  F[RefundService] --> N[(credit_notes)]
  W[Stripe webhook] --> H[StripeEventHandler]
  E --> M[Metrics: MRR, churn, movements]
```

## API

All routes except the webhook need `Authorization: Bearer <BILLING_API_KEY>`.

| Method | Path | What it does |
|---|---|---|
| GET | `/api/dashboard` | MRR, run rate, churn, trial conversion, 12 months of MRR movements, plan mix, aging, what needs attention, recent changes |
| GET | `/api/plans` | Active plans |
| GET | `/api/coupons` | Coupons with how often they've been used |
| GET | `/api/events` | Every subscription change with its MRR effect (`type` filter), paginated |
| GET | `/api/customers` | Customers with their current subscription (`status`, `q`, `sort`), with counts per status |
| POST | `/api/customers` | Create a customer (`name`, `email`, `country`) |
| GET | `/api/customers/{id}` | One customer: subscriptions, invoices, history and what they've paid |
| PUT | `/api/customers/{id}/card` | Save the card on file |
| GET | `/api/customers/{id}/invoices` | The customer's invoices, paginated |
| POST | `/api/customers/{id}/subscriptions` | Subscribe (`plan`, `seats`, `coupon`, `trial`) |
| GET | `/api/subscriptions/{id}` | One subscription, with any scheduled plan or seat change |
| POST | `/api/subscriptions/{id}/change-plan` | Upgrade now with proration, or schedule a downgrade (`plan`, `seats`) |
| POST | `/api/subscriptions/{id}/seats` | Add seats now with proration, or remove them at renewal |
| POST | `/api/subscriptions/{id}/coupon` | Apply a coupon from the next invoice |
| POST | `/api/subscriptions/{id}/cancel` | Cancel at period end (default) or now, with a `reason` |
| POST | `/api/subscriptions/{id}/resume` | Undo a cancellation set for period end |
| GET | `/api/invoices` | Invoices (`view`: open, retrying, paid, refunded, uncollectible, void; `q`), with counts |
| GET | `/api/invoices/{id}` | One invoice: lines, payment tries and credit notes |
| POST | `/api/invoices/{id}/retry` | Charge the card on file now |
| POST | `/api/invoices/{id}/refund` | Refund all or part (`amount_cents`, `reason`, `memo`) |
| POST | `/api/invoices/{id}/pay` | Create a Stripe PaymentIntent and return its client secret |
| POST | `/api/webhooks/stripe` | Stripe events: `payment_intent.succeeded`, `payment_intent.payment_failed` |

Example:

```bash
curl -s localhost:8000/api/customers -H "Authorization: Bearer $BILLING_API_KEY" \
  -H 'Content-Type: application/json' -d '{"name":"Acme","email":"billing@acme.test"}'
curl -s localhost:8000/api/customers/1/subscriptions -H "Authorization: Bearer $BILLING_API_KEY" \
  -H 'Content-Type: application/json' -d '{"plan":"team-monthly","seats":5,"coupon":"LAUNCH25"}'
```

## Run it

Needs PHP 8.3, Composer and PostgreSQL.

```bash
composer install
cp .env.example .env && php artisan key:generate
# set DB_* and BILLING_API_KEY in .env
php artisan migrate --seed      # adds the plans and coupons
php artisan serve
php artisan schedule:work       # in another terminal, runs renewals and retries
```

To load the demo history locally, set `BILLING_DEMO=true` and run `php artisan billing:demo`; it takes a few seconds and replaces all billing data. With `BILLING_DEMO=true` the console is served at `/`.

Tests use a `billing_test` database (see `phpunit.xml`):

```bash
createdb billing_test
php artisan test
```

With Docker:

```bash
APP_KEY=$(php artisan key:generate --show) BILLING_API_KEY=change-me docker compose up --build
```

### Card payments

Recurring charges go through the `PaymentCollector` interface. The demo and the tests use `SimulatedCards`, a made-up card network that behaves like a payment provider's test cards (ending 0002 is always declined, 9995 fails twice and then works, 0069 is expired). A production setup would bind a Stripe off-session adapter in its place. One-off payments already use Stripe: put an `sk_test_...` key in `STRIPE_SECRET`, forward webhooks with the Stripe CLI and copy the `whsec_...` it prints into `STRIPE_WEBHOOK_SECRET`:

```bash
stripe listen --forward-to localhost:8000/api/webhooks/stripe
```

## Layout

```
app/Billing/                  subscriptions, invoices, refunds, billing periods, metrics
app/Billing/Collections/      card collector interface, simulated cards, retries
app/Billing/Payments/         Stripe PaymentIntents
app/Billing/Webhooks/         signature check and event handling
app/Billing/Demo/             the Lumen Notes catalog and the 14-month simulation
app/Http/Controllers/Api/     thin controllers
public/app/                   the billing console (plain JavaScript, no build step)
database/migrations/          schema with the constraints the rules rely on
tests/                        unit and feature tests
```

## Not included

Emails to customers about failed payments, multiple currencies per customer, tax by country, and usage-based pricing. Each would be a new service next to the existing ones.
