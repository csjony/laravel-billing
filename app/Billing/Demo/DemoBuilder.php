<?php

namespace App\Billing\Demo;

use App\Billing\BillingException;
use App\Billing\Collections\DunningService;
use App\Billing\Enums\InvoiceStatus;
use App\Billing\Enums\SubscriptionStatus;
use App\Billing\RefundService;
use App\Billing\SubscriptionService;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The public demo: Lumen Notes, a made-up team notes app, and 14 months of its customers.
 *
 * Every signup, trial, plan change, seat change, coupon, failed payment, retry, refund and
 * cancellation goes through the real billing services, so the demo data obeys the same rules
 * as the API. The simulation runs in an in-memory SQLite database (thousands of small writes
 * are fast there) and the result is copied to Postgres in a few batched inserts.
 */
final class DemoBuilder
{
    /** Tables in the order they are copied (parents first). */
    public const TABLES = ['plans', 'coupons', 'customers', 'subscriptions', 'invoices', 'invoice_lines', 'payment_attempts', 'credit_notes', 'subscription_events'];

    private const CONNECTION = 'demo_sim';

    private SubscriptionService $subscriptions;

    private DunningService $dunning;

    private RefundService $refunds;

    /** @var array<string, Plan> */
    private array $plans = [];

    /** @var array<string, Coupon> */
    private array $coupons = [];

    /** @var array<int, array{0: CarbonImmutable, 1: callable}> work for later days */
    private array $later = [];

    private int $customerNo = 0;

    public function build(CarbonImmutable $now, int $seed = 20261223): array
    {
        $target = DB::getDefaultConnection();
        config(['database.connections.'.self::CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::purge(self::CONNECTION);
        Artisan::call('migrate', ['--database' => self::CONNECTION, '--force' => true]);

        DB::setDefaultConnection(self::CONNECTION);
        try {
            $this->simulate($now->startOfMinute(), $seed);
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
            DB::setDefaultConnection($target);
        }

        $counts = $this->copyTo($target);
        DB::purge(self::CONNECTION);

        return $counts;
    }

    private function simulate(CarbonImmutable $now, int $seed): void
    {
        mt_srand($seed);
        $this->subscriptions = app(SubscriptionService::class);
        $this->dunning = app(DunningService::class);
        $this->refunds = app(RefundService::class);
        $this->later = [];
        $this->customerNo = 0;

        $start = $now->subMonthsNoOverflow(14)->startOfDay();
        $this->at($start);
        $this->createCatalog();

        $days = (int) $start->diffInDays($now->startOfDay());
        for ($d = 0; $d <= $days; $d++) {
            $day = $start->addDays($d);
            $progress = $d / max(1, $days);

            // Billing runs every night: renewals, first charges and retries.
            $this->nightly($day->setTime(3, 0), $now);

            // A week before today, a few cards expire just ahead of renewal, so whatever the
            // date the demo is built on, some invoices are always part way through their retries.
            if ($d === $days - 6) {
                $this->expireCardsBeforeRenewal($day);
            }

            // What happens during the day, in time order.
            $todo = [];
            $signups = $this->poisson((0.3 + 0.42 * $progress) * ($day->isWeekend() ? 0.5 : 1.15));
            for ($i = 0; $i < $signups; $i++) {
                $todo[] = [$day->setTime(mt_rand(8, 21), mt_rand(0, 59)), fn (CarbonImmutable $t) => $this->signup($t, $progress)];
            }
            foreach ($this->later as $k => [$when, $job]) {
                if ($when->lessThan($day->addDay())) {
                    $todo[] = [$when->lessThan($day) ? $day->setTime(9, 0) : $when, $job];
                    unset($this->later[$k]);
                }
            }
            foreach ($this->liveSubscriptions() as $sub) {
                if ($job = $this->dailyChange($sub, $day)) {
                    $todo[] = [$day->setTime(mt_rand(8, 21), mt_rand(0, 59)), $job];
                }
            }
            usort($todo, fn ($a, $b) => $a[0] <=> $b[0]);

            foreach ($todo as [$when, $job]) {
                if ($when->greaterThan($now)) {
                    continue; // the future hasn't happened yet
                }
                $this->at($when);
                try {
                    $job($when);
                } catch (BillingException) {
                    // A change that no longer applies, e.g. the subscription ended earlier today.
                }
                $this->dunning->collectNew($when);
            }
        }

        $this->at($now);
        $this->nightly($now, $now);
    }

    private function nightly(CarbonImmutable $t, CarbonImmutable $now): void
    {
        if ($t->greaterThan($now)) {
            return;
        }
        $this->at($t);
        $this->subscriptions->renewDue($t);
        $this->dunning->collectNew($t);
        $this->dunning->retryDue($t);
        if ($this->subscriptions->errors + $this->dunning->errors > 0) {
            throw new RuntimeException('The simulated billing run hit an error; see the log.');
        }
    }

    private function createCatalog(): void
    {
        [$this->plans, $this->coupons] = Catalog::install();
    }

    private function signup(CarbonImmutable $t, float $progress): void
    {
        $customer = $this->newCustomer();
        $code = $this->pick(['starter-monthly' => 34, 'team-monthly' => 36, 'team-yearly' => 8, 'business-monthly' => 12, 'business-yearly' => 6]);
        $plan = $this->plans[$code];
        $seats = ! $plan->per_seat ? 1 : (str_starts_with($code, 'team') ? $this->skewed(2, 14) : $this->skewed(5, 36));

        $coupon = null;
        $roll = mt_rand(1, 100);
        if ($progress < 0.3 && $roll <= 30) {
            $coupon = $this->coupons['LAUNCH25'];
        } elseif ($roll <= 8) {
            $coupon = $this->coupons['WELCOME10'];
        } elseif ($roll <= 11) {
            $coupon = $this->coupons['NONPROFIT50'];
        }
        if ($coupon && $coupon->max_redemptions !== null && $coupon->fresh()->times_redeemed >= $coupon->max_redemptions) {
            $coupon = null;
        }

        $sub = $this->subscriptions->subscribe($customer, $plan, $t, $seats, $coupon);
        if ($sub->status === SubscriptionStatus::Trialing && mt_rand(1, 100) <= 32) {
            // Didn't stay after the trial.
            $this->schedule($t->addDays(mt_rand(3, 13))->addHours(mt_rand(0, 8)), function (CarbonImmutable $t) use ($sub) {
                $this->subscriptions->cancel($sub, false, $t, $this->pick(['not_using' => 3, 'missing_feature' => 2, 'too_expensive' => 2, 'switched_tool' => 1]));
            });
        }
    }

    /** One subscription's chance of a change today; returns the change, or null. */
    private function dailyChange(Subscription $sub, CarbonImmutable $day): ?callable
    {
        if ($sub->status === SubscriptionStatus::Trialing || $sub->cancel_at_period_end) {
            return null;
        }
        $plan = $sub->plan;
        $chance = fn (float $perMonth) => mt_rand(1, 1_000_000) <= $perMonth * 1_000_000 / 30;
        $monthly = $plan->interval->value === 'month';

        // Cancels at the end of the period.
        if ($chance(match ($plan->tier) {
            1 => 0.045, 2 => 0.025, default => 0.014
        })) {
            return function (CarbonImmutable $t) use ($sub) {
                $reason = $this->pick(['too_expensive' => 4, 'not_using' => 3, 'switched_tool' => 3, 'missing_feature' => 2, 'company_closed' => 1]);
                $this->subscriptions->cancel($sub, true, $t, $reason);
                if (mt_rand(1, 100) <= 22) {
                    // Changed their mind, half of them after a retention offer.
                    $this->schedule($t->addDays(mt_rand(1, 6)), function (CarbonImmutable $t) use ($sub) {
                        $this->subscriptions->resume($sub, $t);
                        if (mt_rand(0, 1)) {
                            $this->subscriptions->applyCoupon($sub, $this->coupons['STAY20'], $t);
                        }
                    });
                }
            };
        }
        if ($plan->per_seat && $chance($plan->tier === 3 ? 0.09 : 0.075)) {
            return fn (CarbonImmutable $t) => $this->subscriptions->changeQuantity($sub, $sub->fresh()->quantity + ($plan->tier === 3 ? mt_rand(2, 9) : mt_rand(1, 4)), $t);
        }
        if ($plan->per_seat && $sub->quantity > 2 && $chance(0.022)) {
            return fn (CarbonImmutable $t) => $this->subscriptions->changeQuantity($sub, max(1, $sub->fresh()->quantity - mt_rand(1, 3)), $t);
        }
        if ($plan->code === 'starter-monthly' && $chance(0.03)) {
            return fn (CarbonImmutable $t) => $this->subscriptions->changePlan($sub, $this->plans['team-monthly'], $t, mt_rand(2, 6));
        }
        if ($plan->code === 'team-monthly' && $sub->quantity >= 4 && $chance(0.014)) {
            return fn (CarbonImmutable $t) => $this->subscriptions->changePlan($sub, $this->plans['business-monthly'], $t, max(5, $sub->fresh()->quantity));
        }
        if ($plan->code === 'business-monthly' && $chance(0.006)) {
            return fn (CarbonImmutable $t) => $this->subscriptions->changePlan($sub, $this->plans['team-monthly'], $t);
        }
        if ($plan->code === 'team-monthly' && $sub->quantity <= 3 && $chance(0.008)) {
            return fn (CarbonImmutable $t) => $this->subscriptions->changePlan($sub, $this->plans['starter-monthly'], $t);
        }
        if ($monthly && $plan->per_seat && $chance(0.009)) {
            $yearly = $this->plans[str_replace('monthly', 'yearly', $plan->code)];

            return fn (CarbonImmutable $t) => $this->subscriptions->changePlan($sub, $yearly, $t);
        }
        if ($chance(0.012)) {
            return fn (CarbonImmutable $t) => $this->refundLatest($sub, $t);
        }

        return null;
    }

    private function refundLatest(Subscription $sub, CarbonImmutable $t): void
    {
        $invoice = $sub->invoices()->where('status', InvoiceStatus::Paid)->where('total_cents', '>', 0)
            ->whereColumn('amount_refunded_cents', '<', 'total_cents')->latest('id')->first();
        if (! $invoice) {
            return;
        }
        $reason = $this->pick(['requested_by_customer' => 3, 'service_issue' => 2, 'duplicate' => 1, 'goodwill' => 1]);
        $left = $invoice->total_cents - $invoice->amount_refunded_cents;
        $amount = in_array($reason, ['duplicate', 'requested_by_customer'], true) ? $left : max(100, intdiv($left * mt_rand(20, 50), 100));
        $memo = ['service_issue' => 'Sync outage credit', 'goodwill' => 'Credit for the billing mix-up', 'duplicate' => 'Charged twice', 'requested_by_customer' => 'Forgot to cancel'][$reason];
        $this->refunds->refund($invoice, min($amount, $left), $reason, $t, $memo);
    }

    private function newCustomer(): Customer
    {
        static $first = ['Harbor', 'Maple', 'Cedar', 'Atlas', 'Copper', 'Juniper', 'Beacon', 'Summit', 'Willow', 'Orchid', 'Granite', 'Falcon', 'Meadow', 'Riverside', 'Bluebird', 'Kestrel', 'Alder', 'Saffron', 'Northgate', 'Larkspur', 'Tidewater', 'Ember', 'Fjord', 'Quarry', 'Hollow', 'Pinecrest', 'Marigold', 'Sable', 'Driftwood', 'Oakline'];
        static $second = ['Studio', 'Labs', '& Co', 'Design', 'Analytics', 'Health', 'Legal', 'Logistics', 'Ventures', 'Media', 'Robotics', 'Architects', 'Dental', 'Coffee', 'Outdoors', 'Learning', 'Finance', 'Clinic', 'Travel', 'Foundation', 'Partners', 'Works', 'Print', 'Bikes'];
        static $countries = ['US' => 34, 'GB' => 14, 'DE' => 10, 'CA' => 8, 'NL' => 6, 'AU' => 6, 'FR' => 5, 'SE' => 4, 'IE' => 4, 'NZ' => 3, 'ES' => 3, 'DK' => 3];

        $n = $this->customerNo++;
        $name = $first[$n % count($first)].' '.$second[(7 * $n + intdiv($n, count($first))) % count($second)];
        if ($n >= count($first) * count($second)) {
            $name .= ' '.(intdiv($n, count($first) * count($second)) + 1);
        }
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(str_replace('&', 'and', $name))), '-');

        // Most cards work; some fail and recover; a few never work (see SimulatedCards).
        $card = $this->pick(['good' => 85, '9995' => 6, '0002' => 5, '0069' => 4]);
        $last4 = $card === 'good' ? sprintf('%04d', mt_rand(1000, 8999)) : $card;
        $customer = Customer::create([
            'name' => $name, 'email' => "billing@$slug.example", 'country' => $this->pick($countries),
            'card_brand' => $this->pick(['visa' => 6, 'mastercard' => 3, 'amex' => 1]), 'card_last4' => $last4,
        ]);

        if (in_array($card, ['0002', '0069'], true) && mt_rand(1, 100) <= 45) {
            // Gets the failed-payment email and puts in a new card a few days later.
            $this->schedule(CarbonImmutable::now()->addDays(mt_rand(20, 75)), fn () => $customer->update(['card_last4' => sprintf('%04d', mt_rand(1000, 8999))]));
        }
        if (mt_rand(1, 100) <= 14) {
            // Comes back after canceling, if they cancel.
            $this->schedule(CarbonImmutable::now()->addDays(mt_rand(45, 220)), function (CarbonImmutable $t) use ($customer) {
                if (! $customer->subscriptions()->where('status', '!=', SubscriptionStatus::Canceled)->exists()) {
                    $customer->update(['card_last4' => sprintf('%04d', mt_rand(1000, 8999))]);
                    $this->subscriptions->subscribe($customer, $this->plans[$this->pick(['starter-monthly' => 1, 'team-monthly' => 2])], $t, 1, null, false);
                }
            });
        }

        return $customer;
    }

    private function expireCardsBeforeRenewal(CarbonImmutable $day): void
    {
        $due = $this->liveSubscriptions()
            ->filter(fn (Subscription $sub) => $sub->status === SubscriptionStatus::Active
                && $sub->current_period_end?->betweenIncluded($day, $day->addDays(4)))
            ->take(3);
        foreach ($due as $sub) {
            $sub->customer->update(['card_last4' => '0002']);
            // Most of them put in a new card part way through the retries.
            $this->schedule($sub->current_period_end->addDays(mt_rand(4, 9)), fn () => $sub->customer->update(['card_last4' => sprintf('%04d', mt_rand(1000, 8999))]));
        }
    }

    private function liveSubscriptions()
    {
        return Subscription::with('plan')->where('status', '!=', SubscriptionStatus::Canceled)->orderBy('id')->get();
    }

    private function schedule(CarbonImmutable $when, callable $job): void
    {
        $this->later[] = [$when, $job];
    }

    /** Moves the clock, so created_at and updated_at read like real history. */
    private function at(CarbonImmutable $t): void
    {
        Carbon::setTestNow($t);
        CarbonImmutable::setTestNow($t);
    }

    private function pick(array $weights): string
    {
        $roll = mt_rand(1, array_sum($weights));
        foreach ($weights as $key => $weight) {
            if (($roll -= $weight) <= 0) {
                return (string) $key;
            }
        }

        return (string) array_key_last($weights);
    }

    /** More small numbers than large ones. */
    private function skewed(int $min, int $max): int
    {
        $r = mt_rand() / mt_getrandmax();

        return $min + (int) floor(($max - $min + 1) * $r * $r);
    }

    private function poisson(float $lambda): int
    {
        $l = exp(-$lambda);
        $k = 0;
        $p = 1.0;
        do {
            $k++;
            $p *= mt_rand() / mt_getrandmax();
        } while ($p > $l);

        return $k - 1;
    }

    /** Replaces the target database's billing data with the simulation's, in batches. */
    private function copyTo(string $target): array
    {
        $source = DB::connection(self::CONNECTION);
        $dest = DB::connection($target);
        $booleans = [];
        foreach (self::TABLES as $table) {
            $booleans[$table] = collect($dest->select("select column_name from information_schema.columns where table_name = ? and data_type = 'boolean'", [$table]))->pluck('column_name')->all();
        }

        $counts = [];
        $dest->transaction(function () use ($source, $dest, $booleans, &$counts) {
            $dest->statement('TRUNCATE '.implode(', ', [...self::TABLES, 'webhook_events', 'idempotency_keys']).' RESTART IDENTITY CASCADE');
            foreach (self::TABLES as $table) {
                $rows = $source->table($table)->orderBy('id')->get()->map(function ($row) use ($booleans, $table) {
                    $row = (array) $row;
                    foreach ($booleans[$table] as $column) {
                        $row[$column] = $row[$column] === null ? null : (bool) $row[$column];
                    }

                    return $row;
                });
                foreach ($rows->chunk(400) as $chunk) {
                    $dest->table($table)->insert($chunk->values()->all());
                }
                $counts[$table] = $rows->count();
                if ($rows->isNotEmpty()) {
                    $dest->statement("select setval(pg_get_serial_sequence('$table', 'id'), (select max(id) from $table))");
                }
            }
        });

        return $counts;
    }
}
