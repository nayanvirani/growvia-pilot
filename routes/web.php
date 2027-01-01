<?php

use App\Http\Controllers\HookController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\OAuthController;
use App\Http\Controllers\Tenant\AccountController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/automation/{workflow}/{secret}', HookController::class)->whereNumber('workflow')->middleware('throttle:webhooks')->withoutMiddleware('web');
Route::post('/webhooks/{platform}/{uuid}', WebhookController::class)->whereIn('platform', ['shopify', 'woocommerce'])->whereUuid('uuid')->middleware('throttle:webhooks');
Route::get('/integrations/{provider}/callback', [OAuthController::class, 'callback'])->whereIn('provider', ['shopify', 'etsy', 'alibaba', 'meta', 'google', 'pinterest', 'mailchimp'])->middleware('auth:web');
Route::get('/media/{token}/{size}.jpg', MediaController::class)->where(['token' => '[A-Za-z0-9]{40}', 'size' => '\d{3,4}x\d{3,4}'])->withoutMiddleware('web');
Route::get('/verify-email/{id}/{hash}', [AccountController::class, 'verify'])->middleware(['auth:web', 'signed', 'throttle:10,1'])->name('verification.verify');
Route::get('/confirm-email/{id}/{hash}', [AccountController::class, 'confirmEmail'])->middleware(['auth:web', 'signed', 'throttle:10,1'])->name('email.confirm');

// Two separate browser apps: the platform for super admins and the workspace for tenants.
Route::view('/admin/{any?}', 'app', ['side' => 'admin'])->where('any', '.*');
Route::view('/{any?}', 'app', ['side' => 'tenant'])->where('any', '^(?!api/|webhooks/|build/|storage/|media/).*$')->name('login');
