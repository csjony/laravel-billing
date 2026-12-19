<?php

namespace App\Console\Commands;

use App\Billing\SubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class RenewSubscriptions extends Command
{
    protected $signature = 'billing:renew';

    protected $description = 'Renew subscriptions whose period ended and mark overdue ones past due';

    public function handle(SubscriptionService $subscriptions): int
    {
        $now = CarbonImmutable::now();
        $renewed = $subscriptions->renewDue($now);
        $overdue = $subscriptions->markOverdue($now);

        $this->info("Renewed {$renewed} subscription(s); {$overdue} marked past due.");

        return self::SUCCESS;
    }
}
