<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamps();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            // Money is stored as integer minor units (cents) to avoid rounding errors.
            $table->unsignedInteger('price_cents');
            $table->char('currency', 3);
            $table->string('interval');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained();
            // A downgrade waits for the end of the paid period.
            $table->foreignId('pending_plan_id')->nullable()->constrained('plans');
            $table->string('status');
            // Periods are counted from this moment, so a plan started on Jan 31 renews on
            // Feb 28 and then Mar 31, not Mar 28.
            $table->timestampTz('billing_anchor');
            $table->timestampTz('current_period_start');
            $table->timestampTz('current_period_end');
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestampTz('canceled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'current_period_end']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number')->nullable()->unique();
            $table->string('reason');
            $table->string('status');
            $table->char('currency', 3);
            $table->integer('subtotal_cents');
            $table->integer('tax_cents');
            $table->integer('total_cents');
            $table->timestampTz('period_start');
            $table->timestampTz('period_end');
            $table->timestampTz('due_at');
            $table->timestampTz('paid_at')->nullable();
            $table->string('stripe_payment_intent_id')->nullable()->unique();
            $table->timestamps();

            // A subscription is billed once per period and reason, even if renewal runs twice.
            $table->unique(['subscription_id', 'period_start', 'reason']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->string('description');
            $table->integer('amount_cents');
            $table->timestamps();
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider');
            $table->string('event_id');
            $table->string('type');
            $table->string('outcome');
            $table->timestamps();

            // Providers retry deliveries; each event is processed once.
            $table->unique(['provider', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('customers');
    }
};
