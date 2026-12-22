<?php

namespace App\Console\Commands;

use App\Billing\Enums\InvoiceStatus;
use App\Billing\SubscriptionService;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Plan;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The public demo: plans and a few made-up customers with some billing history.
 * Runs at every start of the demo container, so it always starts from the same place.
 */
class LoadDemo extends Command
{
    protected $signature = 'billing:demo';

    protected $description = 'Replace all customers with the public demo data (only with BILLING_DEMO=true)';

    public function handle(SubscriptionService $subscriptions): int
    {
        if (! config('billing.demo')) {
            $this->error('Refusing to load demo data: BILLING_DEMO is not true.');

            return self::FAILURE;
        }

        DB::statement('TRUNCATE invoice_lines, invoices, subscriptions, webhook_events, customers RESTART IDENTITY CASCADE');
        app(DatabaseSeeder::class)->run();
        $plan = fn (string $code) => Plan::where('code', $code)->firstOrFail();
        $now = CarbonImmutable::now();

        // name, email, plan, started this many days ago
        $people = [
            ['Northwind Studio', 'billing@northwind.example', 'pro-monthly', 75],
            ['Lena Novak', 'lena@novak.example', 'starter-monthly', 9],
            ['Harbor & Co', 'accounts@harbor.example', 'pro-yearly', 200],
            ["Kai's Bakery", 'kai@bakery.example', 'starter-monthly', 40],
        ];
        foreach ($people as [$name, $email, $code, $daysAgo]) {
            $customer = Customer::create(['name' => $name, 'email' => $email]);
            $subscriptions->subscribe($customer, $plan($code), $now->subDays($daysAgo));
        }

        // Renew everything up to today, then mark the history as paid; this period's invoices stay open.
        $subscriptions->renewDue($now);
        Invoice::where('period_end', '<=', $now)->orWhere('period_start', '<', $now->subDays(20))
            ->update(['status' => InvoiceStatus::Paid, 'paid_at' => DB::raw('period_start + interval \'2 days\'')]);

        $kai = Customer::where('email', 'kai@bakery.example')->firstOrFail()->subscriptions()->firstOrFail();
        $subscriptions->cancel($kai, true, $now);

        $this->info('Demo data loaded.');

        return self::SUCCESS;
    }
}
