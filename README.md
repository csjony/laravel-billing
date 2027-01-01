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
- Card charges that survive a crash or a lost answer: recorded first, sent with an idempotency key outside any database transaction, and finished by the next run without charging twice.
- Stripe end to end: saved cards (SetupIntents), charges while the customer is away, refunds, and signed webhooks processed once.
- MRR, churn and revenue movements rebuilt from an event log, with feature tests for each lifecycle path.

**Code worth reading**

| File | Why |
| --- | --- |
| [`app/Billing/SubscriptionService.php`](app/Billing/SubscriptionService.php) | `changePlan`: prorated upgrades now, downgrades at renewal |
| [`app/Billing/Collections/DunningService.php`](app/Billing/Collections/DunningService.php) | How a charge is recorded, sent and settled, and what happens when the answer is lost |
| [`tests/Feature/SafeCollectionTest.php`](tests/Feature/SafeCollectionTest.php) | Crashes, lost answers, two workers and a cancellation in the middle of a charge |
| [`app/Billing/Collections/StripeCards.php`](app/Billing/Collections/StripeCards.php) | Off-session charges on Stripe, and how each answer is read |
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
- **Proration.** Upgrades and added seats apply now, with an invoice for the time left in the period. Downgrades, fewer seats and monthly-to-yearly switches wait for the renewal, so customers keep what they paid for. The credit for unused time is for what the period cost after its discount, not for the list price.
- **Trials and coupons.** A plan can start with a free trial that turns into the first invoice when it ends; a customer coming back doesn't get a second one. Coupons take a percentage or an amount off once, for some months, or for good, with a redemption limit that holds under concurrent sign-ups.
- **Failed payments.** New invoices are charged from the card on file. A decline puts the subscription past due and schedules retries after 3, 5 and 7 days (`config/billing.php`). A later payment brings it back to active; after the last failed try the invoice is written off and the subscription ends as involuntary churn.
- **Charges that can't happen twice.** A card charge can't be rolled back, so it never happens inside a database transaction. The attempt is recorded first with an idempotency key, then the provider is asked with no locks held, then the answer is recorded. If the process dies or the provider goes quiet in between, the next run sends the same key again and gets the first charge's answer. After a day, when providers forget keys, the invoice waits for a person (`billing:resolve-charge`) instead of risking a second charge. A unique index allows one charge in flight per invoice.
- **Only the customer's failures count.** A bad API key or a provider outage uses up no retries and cancels nobody, and pressing *Charge now* on a declined card doesn't bring the cancellation forward.
- **Refunds.** Full or partial refunds of a paid invoice, each a numbered credit note with a reason, never more than what's left to refund. For an invoice paid through Stripe the money goes back through Stripe, with the credit note's id as the key; the note stays pending until Stripe answers, and a refused refund frees the amount again.
- **Requests that are safe to repeat.** Any POST can carry an `Idempotency-Key`: the first answer is kept for a day and returned again, so a refund whose response got lost isn't made twice.
- **MRR from an event log.** Every change to a subscription writes an event with its MRR before and after. MRR on any day is the sum of the changes up to then, so the monthly movements (new, expansion, reactivation, contraction, churn), churn rates and trial conversion all come from the same records (`app/Billing/Metrics.php`).
- **Safe renewals.** `php artisan billing:renew` (scheduled every 15 minutes) locks each subscription row, converts finished trials, applies scheduled cancellations, plan and seat changes, ends expired discounts, catches up on missed periods, and invoices each period exactly once (a unique index backs this up). One broken subscription doesn't stop the others; the command reports it and exits with an error. Then it charges new invoices and retries the ones that are due.
- **Stripe without double charges.** An invoice has one PaymentIntent: opening the payment page again continues the same payment. Before the card on file is charged, a payment left open on that page is closed, or the charge waits if it can't be. Money that arrives twice anyway is put on record and logged as critical. No card data touches this server; cards are saved with a SetupIntent in the browser.
- **Webhooks done properly.** The `Stripe-Signature` header is checked with HMAC-SHA256 and a 5-minute replay window. Each event is recorded and applied in one transaction, keyed by event id, so Stripe's retries are processed once. An amount or currency that doesn't match the invoice is logged and never marks it paid. Without a signing secret every webhook is refused, because an empty secret is one anyone can sign with.
- **Rules the database keeps.** Check constraints and unique indexes hold what must never break whatever the code does: totals add up, refunds stay within the total, one live subscription per customer, one invoice per period, and a customer with invoices can't be deleted.
- **A demo that obeys the rules.** `app/Billing/Demo/DemoBuilder.php` simulates 14 months day by day (sign-ups, trials, upgrades, seats, coupons, declines, refunds, cancellations, comebacks) through the real services, in an in-memory SQLite database, then copies the result to PostgreSQL in batches. A test checks every invoice and every MRR figure in that history.
- **Tests.** 78 PHPUnit tests on a real PostgreSQL database: billing periods, tax rounding, the subscription lifecycle with time travel, trials, seats, coupons, retries and write-offs, refunds, MRR movements, charges interrupted half way, Stripe's requests and answers (faked HTTP), every webhook path, and the consistency of the simulated history. Pint keeps the style consistent; CI runs both and builds the Docker image.

```mermaid
flowchart LR
  API[REST API] --> S[SubscriptionService]
  R[billing:renew] --> S
  S --> I[InvoiceGenerator]
  S --> E[(subscription_events)]
  R --> D[DunningService]
  D --> C[PaymentCollector: Stripe or simulated]
  D --> S
  F[RefundService] --> N[(credit_notes)]
  F --> P[Stripe]
  C --> P
  W[Stripe webhook] --> H[StripeEventHandler]
  E --> M[Metrics: MRR, churn, movements]
```

## API

All routes except the webhook need `Authorization: Bearer <BILLING_API_KEY>`. A POST may carry an `Idempotency-Key`. A broken rule answers 422; 503 means the payment provider didn't answer, and the same request can be sent again.

| Method | Path | What it does |
|---|---|---|
| GET | `/api/dashboard` | MRR, run rate, churn, trial conversion, 12 months of MRR movements, plan mix, aging, what needs attention, recent changes |
| GET | `/api/plans` | Active plans |
| GET | `/api/coupons` | Coupons with how often they've been used |
| GET | `/api/events` | Every subscription change with its MRR effect (`type` filter), paginated |
| GET | `/api/customers` | Customers with their current subscription (`status`, `q`, `sort`), with counts per status |
| POST | `/api/customers` | Create a customer (`name`, `email`, `country`) |
| GET | `/api/customers/{id}` | One customer: subscriptions, invoices, history and what they've paid |
| POST | `/api/customers/{id}/setup-intent` | Start saving a card: returns a client secret for Stripe.js |
| PUT | `/api/customers/{id}/card` | Save the card on file, from a finished SetupIntent (`setup_intent`) |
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

Cards on file are charged through the `PaymentCollector` interface, chosen with `BILLING_COLLECTOR`:

- `stripe` (the default): `StripeCards` charges the saved card off session. Set `BILLING_AUTO_COLLECT=true` to charge new invoices by themselves.
- `simulated` (the demo and the tests): a made-up card network that behaves like a provider's test cards (ending 0002 is always declined, 9995 fails twice and then works, 0069 is expired). It marks invoices paid without moving money, so it refuses to start in production outside the demo.

The Stripe code is tested against faked HTTP answers, not against Stripe's own test mode. To try it there, put an `sk_test_...` key in `STRIPE_SECRET`, forward webhooks with the Stripe CLI and copy the `whsec_...` it prints into `STRIPE_WEBHOOK_SECRET`:

```bash
stripe listen --forward-to localhost:8000/api/webhooks/stripe
```

## Layout

```
app/Billing/                  subscriptions, invoices, refunds, billing periods, metrics
app/Billing/Collections/      card collector interface, simulated cards, retries
app/Billing/Payments/         payment pages, saved cards and refunds on Stripe
app/Billing/Stripe/           the HTTP client: what counts as an answer and what doesn't
app/Billing/Webhooks/         signature check and event handling
app/Billing/Demo/             the Lumen Notes catalog and the 14-month simulation
app/Http/Controllers/Api/     thin controllers
public/app/                   the billing console (plain JavaScript, no build step)
database/migrations/          schema with the constraints the rules rely on
tests/                        unit and feature tests
```

## Not included

Emails to customers about failed payments, disputes (chargebacks), multiple currencies per customer, tax by country, and usage-based pricing. Each would be a new service next to the existing ones.
