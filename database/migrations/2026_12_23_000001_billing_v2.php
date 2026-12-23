<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Seats, trials, coupons, dunning, credit notes and the subscription history behind MRR. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->string('description')->default('');
            // Per-seat plans charge price_cents for each seat.
            $table->boolean('per_seat')->default(false);
            $table->unsignedSmallInteger('trial_days')->default(0);
            // Orders plans from smallest to largest, to tell an upgrade from a downgrade.
            $table->unsignedSmallInteger('tier')->default(0);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->char('country', 2)->default('US');
            // The card on file, as the payment provider describes it. Never the number.
            $table->string('card_brand')->nullable();
            $table->string('card_last4', 4)->nullable();
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->unsignedTinyInteger('percent_off')->nullable();
            $table->unsignedInteger('amount_off_cents')->nullable();
            // once, repeating (for duration_months) or forever.
            $table->string('duration');
            $table->unsignedSmallInteger('duration_months')->nullable();
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->unsignedInteger('times_redeemed')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->unsignedInteger('quantity')->default(1);
            // Fewer seats wait for the end of the paid period, like a downgrade.
            $table->unsignedInteger('pending_quantity')->nullable();
            $table->timestampTz('trial_ends_at')->nullable();
            $table->foreignId('coupon_id')->nullable()->constrained();
            $table->timestampTz('discount_ends_at')->nullable();
            // Monthly recurring revenue after discounts, kept with every change.
            $table->integer('mrr_cents')->default(0);
            $table->string('cancel_reason')->nullable();
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->integer('discount_cents')->default(0);
            $table->integer('amount_refunded_cents')->default(0);
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->index(['status', 'next_attempt_at']);
        });

        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->integer('amount_cents');
            $table->string('status'); // succeeded or failed
            $table->string('failure_code')->nullable();
            $table->string('source'); // automatic, manual or webhook
            $table->timestampTz('attempted_at');
            $table->timestamps();
        });

        Schema::create('credit_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->string('number')->nullable()->unique();
            $table->integer('amount_cents');
            $table->string('reason');
            $table->string('memo')->default('');
            $table->timestamps();
        });

        // Every change to a subscription's revenue, so MRR can be rebuilt for any month.
        Schema::create('subscription_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->integer('mrr_before_cents')->default(0);
            $table->integer('mrr_after_cents')->default(0);
            $table->integer('mrr_delta_cents')->default(0);
            $table->jsonb('detail')->default('{}');
            $table->timestampTz('occurred_at');
            $table->timestamps();
            $table->index('occurred_at');
            $table->index(['customer_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_events');
        Schema::dropIfExists('credit_notes');
        Schema::dropIfExists('payment_attempts');
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn(['discount_cents', 'amount_refunded_cents', 'attempt_count', 'next_attempt_at']));
        Schema::table('subscriptions', function (Blueprint $t) {
            $t->dropConstrainedForeignId('coupon_id');
            $t->dropColumn(['quantity', 'pending_quantity', 'trial_ends_at', 'discount_ends_at', 'mrr_cents', 'cancel_reason']);
        });
        Schema::dropIfExists('coupons');
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['country', 'card_brand', 'card_last4']));
        Schema::table('plans', fn (Blueprint $t) => $t->dropColumn(['description', 'per_seat', 'trial_days', 'tier']));
    }
};
