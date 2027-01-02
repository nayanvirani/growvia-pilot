<?php

use App\Http\Controllers\ContactFormController;
use App\Http\Controllers\HookController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\OAuthController;
use App\Http\Controllers\SplitScriptController;
use App\Http\Controllers\Tenant\AccountController;
use App\Http\Controllers\WebhookController;
use App\Platform\Providers;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/automation/{workflow}/{secret}', HookController::class)->whereNumber('workflow')->middleware('throttle:webhooks')->withoutMiddleware('web');
Route::post('/webhooks/enquiry/{key}', ContactFormController::class)->where('key', '[A-Za-z0-9]{40}')->middleware(['throttle:10,1', 'throttle:webhooks'])->withoutMiddleware('web');
Route::post('/webhooks/{platform}/{uuid}', WebhookController::class)->whereIn('platform', ['shopify', 'woocommerce'])->whereUuid('uuid')->middleware('throttle:webhooks');
Route::get('/integrations/{provider}/callback', [OAuthController::class, 'callback'])->whereIn('provider', Providers::SIGN_IN)->middleware('auth:web');
// The script for split tests, loaded by the pages of a shop.
Route::controller(SplitScriptController::class)->where(['key' => '[A-Za-z0-9]{24}', 'token' => '\d+-[0-9a-f]{32}'])->withoutMiddleware('web')->group(function () {
    Route::get('/t/{key}.js', 'script')->middleware('throttle:600,1');
    Route::post('/t/{key}/seen', 'seen')->middleware('throttle:120,1');
    Route::get('/t/{key}/preview/{token}', 'preview')->middleware('throttle:60,1');
});
Route::get('/media/{token}/{size}.jpg', MediaController::class)->where(['token' => '[A-Za-z0-9]{40}', 'size' => '\d{3,4}x\d{3,4}'])->withoutMiddleware('web');
Route::get('/verify-email/{id}/{hash}', [AccountController::class, 'verify'])->middleware(['auth:web', 'signed', 'throttle:10,1'])->name('verification.verify');
Route::get('/confirm-email/{id}/{hash}', [AccountController::class, 'confirmEmail'])->middleware(['auth:web', 'signed', 'throttle:10,1'])->name('email.confirm');

// Lets a phone keep the workspace side like an app.
Route::get('/app.webmanifest', fn () => response()->json([
    'name' => config('app.name'), 'short_name' => mb_substr(config('app.name'), 0, 12), 'id' => '/', 'start_url' => '/', 'scope' => '/', 'display' => 'standalone', 'background_color' => '#ffffff', 'theme_color' => '#17365D',
    'icons' => array_map(fn ($s) => ['src' => "/icon-{$s}.png", 'sizes' => "{$s}x{$s}", 'type' => 'image/png', 'purpose' => 'any'], [192, 512]),
], 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'public, max-age=3600'], JSON_UNESCAPED_SLASHES))->withoutMiddleware('web');

// Two separate browser apps: the platform for super admins and the workspace for tenants.
Route::view('/admin/{any?}', 'app', ['side' => 'admin'])->where('any', '.*');
Route::view('/{any?}', 'app', ['side' => 'tenant'])->where('any', '^(?!api/|webhooks/|build/|storage/|media/).*$')->name('login');
