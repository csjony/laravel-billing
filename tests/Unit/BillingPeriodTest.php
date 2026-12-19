<?php

namespace Tests\Unit;

use App\Billing\BillingPeriod;
use App\Billing\Enums\PlanInterval;
use App\Billing\InvoiceGenerator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class BillingPeriodTest extends TestCase
{
    public function test_month_end_anchor_does_not_drift(): void
    {
        $anchor = CarbonImmutable::parse('2026-01-31 09:00:00', 'UTC');

        $feb = BillingPeriod::nextBoundary($anchor, PlanInterval::Month, $anchor);
        $mar = BillingPeriod::nextBoundary($anchor, PlanInterval::Month, $feb);

        $this->assertSame('2026-02-28 09:00:00', $feb->toDateTimeString());
        $this->assertSame('2026-03-31 09:00:00', $mar->toDateTimeString());
    }

    public function test_yearly_from_leap_day(): void
    {
        $anchor = CarbonImmutable::parse('2028-02-29', 'UTC');

        $this->assertSame('2029-02-28', BillingPeriod::nextBoundary($anchor, PlanInterval::Year, $anchor)->toDateString());
    }

    public function test_next_boundary_skips_to_the_first_one_after(): void
    {
        $anchor = CarbonImmutable::parse('2026-01-15', 'UTC');
        $after = CarbonImmutable::parse('2026-06-20', 'UTC');

        $this->assertSame('2026-07-15', BillingPeriod::nextBoundary($anchor, PlanInterval::Month, $after)->toDateString());
    }

    public function test_tax_rounds_half_up(): void
    {
        $this->assertSame(180, InvoiceGenerator::tax(900, 2000));
        $this->assertSame(1, InvoiceGenerator::tax(5, 1000));   // 0.5 cents rounds up
        $this->assertSame(0, InvoiceGenerator::tax(4, 1000));   // 0.4 cents rounds down
        $this->assertSame(0, InvoiceGenerator::tax(900, 0));
    }
}
