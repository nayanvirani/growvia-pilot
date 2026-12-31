<?php

namespace App\Providers;

use App\Ai\AiRouter;
use App\Mail\FailoverTransport;
use App\Platform\ProviderPool;
use App\Platform\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(AiRouter::class);
    }

    public function boot(): void
    {
        // Controllers only pass validated fields, and lazy loading in a loop fails while developing.
        Model::unguard();
        Model::preventLazyLoading(! $this->app->isProduction());

        Settings::apply();
        // Long-running workers pick up changed settings with the next job.
        Event::listen(JobProcessing::class, fn (JobProcessing $e) => $e->connectionName === 'sync' ?: Settings::apply());
        // Lets the overview say when background work is not running.
        // Returns nothing on purpose: a listener that returns false makes the worker pause, and saving the same value twice does.
        Event::listen(Looping::class, function (Looping $e): void {
            Cache::put('worker:'.(str_contains($e->queue, 'agent') ? 'agent' : 'main'), now()->getTimestamp(), 600);
        });
        // Names and comments people typed cannot turn into links in our e-mails.
        Markdown::withSecuredEncoding();
        Mail::extend('growvia', fn () => new FailoverTransport(new ProviderPool('mail')));

        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(300)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('auth', fn (Request $r) => array_filter([Limit::perMinute(30)->by($r->ip()), $r->filled('email') ? Limit::perMinute(6)->by(mb_strtolower($r->string('email')).'|'.$r->ip()) : null]));
        RateLimiter::for('ai', fn (Request $r) => Limit::perMinute(20)->by('ai:'.$r->user()?->id));
        RateLimiter::for('webhooks', fn (Request $r) => Limit::perMinute(600)->by($r->path()));
        Password::defaults(fn () => Password::min(8)->letters()->numbers());
    }
}
