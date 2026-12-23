<?php

namespace App\Console\Commands;

use App\Billing\Collections\DunningService;
use App\Billing\SubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** The nightly billing run (scheduled in routes/console.php). */
class RenewSubscriptions extends Command
{
    protected $signature = 'billing:renew';

    protected $description = 'Renew subscriptions whose period ended, charge new invoices, retry failed payments and mark overdue ones past due';

    public function handle(SubscriptionService $subscriptions, DunningService $dunning): int
    {
        $now = CarbonImmutable::now();
        $renewed = $subscriptions->renewDue($now);
        [$charged, $retried] = config('billing.auto_collect') ? [$dunning->collectNew($now), $dunning->retryDue($now)] : [0, 0];
        $overdue = $subscriptions->markOverdue($now);

        $this->info("Renewed {$renewed} subscription(s); charged {$charged} and retried {$retried} invoice(s); {$overdue} marked past due.");

        return self::SUCCESS;
    }
}
