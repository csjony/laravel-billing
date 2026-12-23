<?php

namespace App\Console\Commands;

use App\Billing\Demo\DemoBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * The public demo: Lumen Notes, a made-up team notes app, with 14 months of customers.
 * Runs at every start of the demo container, so it always starts from the same place.
 */
class LoadDemo extends Command
{
    protected $signature = 'billing:demo';

    protected $description = 'Replace all billing data with the public demo (only with BILLING_DEMO=true)';

    public function handle(DemoBuilder $builder): int
    {
        if (! config('billing.demo')) {
            $this->error('Refusing to load demo data: BILLING_DEMO is not true.');

            return self::FAILURE;
        }

        $started = microtime(true);
        $counts = $builder->build(CarbonImmutable::now());
        $this->info(sprintf('Demo data loaded in %.1fs: %s', microtime(true) - $started,
            collect($counts)->map(fn ($n, $t) => "$n $t")->implode(', ')));

        return self::SUCCESS;
    }
}
