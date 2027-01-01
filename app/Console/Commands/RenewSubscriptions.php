<?php

namespace App\Console\Commands;

use App\Billing\Collections\DunningService;
use App\Billing\RefundService;
use App\Billing\SubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** The billing run (scheduled in routes/console.php). */
class RenewSubscriptions extends Command
{
    protected $signature = 'billing:renew';

    protected $description = 'Renew subscriptions whose period ended, finish charges and refunds that got no answer, charge new invoices, retry failed payments and mark overdue ones past due';

    public function handle(SubscriptionService $subscriptions, DunningService $dunning, RefundService $refunds): int
    {
        $now = CarbonImmutable::now();
        $recovered = $dunning->recover($now) + $refunds->finishPending($now);
        $renewed = $subscriptions->renewDue($now);
        [$charged, $retried] = config('billing.auto_collect') ? [$dunning->collectNew($now), $dunning->retryDue($now)] : [0, 0];
        $overdue = $subscriptions->markOverdue($now);
        DB::table('idempotency_keys')->where('created_at', '<', $now->subDay())->delete();

        $this->info("Renewed {$renewed} subscription(s); charged {$charged} and retried {$retried} invoice(s); {$overdue} marked past due.");
        if ($recovered > 0) {
            $this->info("Settled {$recovered} charge(s) or refund(s) that had been left without an answer.");
        }
        if ($errors = $subscriptions->errors + $dunning->errors) {
            $this->error("{$errors} could not be processed and will be tried again; see the log.");

            return self::FAILURE; // so the scheduler's monitoring notices
        }

        return self::SUCCESS;
    }
}
