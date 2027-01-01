<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Charges that survive a crash, refunds that reach the payment provider, and the rules that
 * must hold whatever the code does, kept by the database itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('stripe_customer_id')->nullable()->unique();
            $table->string('stripe_payment_method_id')->nullable();
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            // A coupon added mid-period starts with the next invoice; null means from the start.
            $table->timestampTz('discount_starts_at')->nullable();
        });

        Schema::table('payment_attempts', function (Blueprint $table) {
            // Written before the card is charged, and sent with the charge. Sending the same
            // attempt again can't charge twice.
            $table->string('idempotency_key')->nullable()->unique();
            // The provider's id for the payment (pi_...).
            $table->string('provider_ref')->nullable()->index();
            $table->index(['status', 'attempted_at']);
        });

        Schema::table('credit_notes', function (Blueprint $table) {
            // pending until the provider confirms the refund, then succeeded or failed.
            $table->string('status')->default('succeeded');
            $table->string('provider_ref')->nullable();
        });

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('status')->nullable(); // null while the first request runs
            $table->longText('body')->nullable();
            $table->timestampTz('created_at')->index();
        });

        // One charge in flight per invoice, and one live subscription per customer.
        DB::statement("create unique index payment_attempts_one_in_flight on payment_attempts (invoice_id) where status = 'processing'");
        DB::statement("create unique index subscriptions_one_live on subscriptions (customer_id) where status <> 'canceled'");

        if (DB::getDriverName() !== 'pgsql') {
            return; // the demo is simulated in SQLite, then copied into PostgreSQL's constraints
        }

        // A period is billed once. Upgrades and added seats may happen twice in one second.
        DB::statement('alter table invoices drop constraint invoices_subscription_id_period_start_reason_unique');
        DB::statement("create unique index invoices_one_per_period on invoices (subscription_id, period_start) where reason in ('subscription_create', 'subscription_cycle')");

        // 10,000 seats on an expensive plan don't fit in 32 bits.
        foreach (['invoices' => ['subtotal_cents', 'discount_cents', 'tax_cents', 'total_cents', 'amount_refunded_cents'],
            'invoice_lines' => ['amount_cents'], 'payment_attempts' => ['amount_cents'], 'credit_notes' => ['amount_cents'],
            'subscriptions' => ['mrr_cents'], 'subscription_events' => ['mrr_before_cents', 'mrr_after_cents', 'mrr_delta_cents']] as $table => $columns) {
            DB::statement("alter table $table ".implode(', ', array_map(fn ($c) => "alter column $c type bigint", $columns)));
        }

        foreach ([
            'invoices' => [
                'totals_add_up' => 'subtotal_cents >= 0 and tax_cents >= 0 and total_cents = subtotal_cents + tax_cents',
                'refund_within_total' => 'amount_refunded_cents between 0 and total_cents',
                'known_status' => "status in ('open', 'paid', 'void', 'uncollectible')",
                'paid_has_a_date' => "status <> 'paid' or paid_at is not null",
            ],
            'subscriptions' => [
                'known_status' => "status in ('trialing', 'active', 'past_due', 'canceled')",
                'has_seats' => 'quantity >= 1',
                'period_moves_forward' => 'current_period_end > current_period_start',
            ],
            'payment_attempts' => ['known_status' => "status in ('processing', 'succeeded', 'failed', 'not_sent', 'unknown')"],
            'credit_notes' => ['amount_is_positive' => 'amount_cents > 0', 'known_status' => "status in ('pending', 'succeeded', 'failed')"],
            'subscription_events' => ['delta_adds_up' => 'mrr_delta_cents = mrr_after_cents - mrr_before_cents'],
        ] as $table => $checks) {
            foreach ($checks as $name => $rule) {
                DB::statement("alter table $table add constraint {$table}_{$name} check ($rule)");
            }
        }

        // Deleting a customer must never take its invoices, payments and refunds with it.
        foreach ([['subscriptions', 'customer_id', 'customers'], ['invoices', 'customer_id', 'customers'], ['invoices', 'subscription_id', 'subscriptions'],
            ['payment_attempts', 'invoice_id', 'invoices'], ['credit_notes', 'invoice_id', 'invoices'],
            ['subscription_events', 'customer_id', 'customers'], ['subscription_events', 'subscription_id', 'subscriptions']] as [$table, $column, $parent]) {
            DB::statement("alter table $table drop constraint {$table}_{$column}_foreign");
            DB::statement("alter table $table add constraint {$table}_{$column}_foreign foreign key ($column) references $parent (id) on delete restrict");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('This migration protects financial records and is not reversible.');
    }
};
