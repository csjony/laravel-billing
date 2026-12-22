<?php

use Illuminate\Support\Facades\Route;

// The public demo serves a small billing portal; otherwise this is an API-only service.
Route::get('/', fn () => config('billing.demo')
    ? response(file_get_contents(public_path('app/index.html')))->header('Content-Type', 'text/html; charset=utf-8')
    : response()->json(['service' => 'laravel-billing', 'docs' => 'See README.md']));

// The portal is a browser app, so in the demo it needs the API key. The demo's data is made up.
Route::get('demo/config', fn () => config('billing.demo')
    ? response()->json(['api_key' => config('billing.api_key'), 'payments' => (string) config('billing.stripe.secret') !== ''])
    : abort(404));
