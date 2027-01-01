<?php

namespace App\Console\Commands;

use App\Billing\Collections\ChargeResult;
use App\Billing\Collections\DunningService;
use App\Models\PaymentAttempt;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Records what a person found at the provider for a charge whose answer was lost. */
class ResolveCharge extends Command
{
    protected $signature = 'billing:resolve-charge {attempt : The payment attempt id} {outcome : paid or not-charged} {--ref= : The provider\'s payment id}';

    protected $description = 'Settle a charge whose outcome is unknown, after looking it up at the payment provider';

    public function handle(DunningService $dunning): int
    {
        $attempt = PaymentAttempt::where('status', PaymentAttempt::UNKNOWN)->find($this->argument('attempt'));
        $result = match ($this->argument('outcome')) {
            'paid' => ChargeResult::succeeded($this->option('ref')),
            'not-charged' => ChargeResult::notSent('not_charged'),
            default => null,
        };
        if (! $attempt || ! $result) {
            $this->error($attempt ? 'The outcome must be "paid" or "not-charged".' : 'No charge with an unknown outcome has this id.');

            return self::INVALID;
        }
        $dunning->settle($attempt, $result, CarbonImmutable::now());
        $this->info("Attempt {$attempt->id} is settled; invoice {$attempt->invoice->fresh()->number} is {$attempt->invoice->fresh()->status->value}.");

        return self::SUCCESS;
    }
}
