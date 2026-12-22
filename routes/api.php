<?php

use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\StripeWebhookController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Middleware\RequireApiKey;
use Illuminate\Support\Facades\Route;

// Stripe signs its requests, so this route checks the signature instead of an API key.
Route::post('webhooks/stripe', StripeWebhookController::class)->middleware('throttle:webhooks');

Route::middleware([RequireApiKey::class, 'throttle:api'])->group(function () {
    Route::get('plans', [PlanController::class, 'index']);

    Route::get('customers', [CustomerController::class, 'index']);
    Route::post('customers', [CustomerController::class, 'store']);
    Route::get('customers/{customer}', [CustomerController::class, 'show']);
    Route::get('customers/{customer}/invoices', [CustomerController::class, 'invoices']);
    Route::post('customers/{customer}/subscriptions', [SubscriptionController::class, 'store']);

    Route::get('subscriptions/{subscription}', [SubscriptionController::class, 'show']);
    Route::post('subscriptions/{subscription}/cancel', [SubscriptionController::class, 'cancel']);
    Route::post('subscriptions/{subscription}/resume', [SubscriptionController::class, 'resume']);
    Route::post('subscriptions/{subscription}/change-plan', [SubscriptionController::class, 'changePlan']);

    Route::get('invoices/{invoice}', [InvoiceController::class, 'show']);
    Route::post('invoices/{invoice}/pay', [InvoiceController::class, 'pay']);
});
