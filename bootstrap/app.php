<?php

use App\Http\Middleware\RequireAbility;
use App\Http\Middleware\RequireFeature;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SuperAdmin;
use App\Platform\ErrorLog;
use App\Support\UserError;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // The browser app is on the same address, so its API uses the normal session and CSRF protection.
        then: fn () => Route::middleware(['web', 'throttle:api'])->prefix('api')->group(__DIR__.'/../routes/api.php'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->alias(['tenant' => ResolveTenant::class, 'can.do' => RequireAbility::class, 'feature' => RequireFeature::class, 'super' => SuperAdmin::class]);
        // The tenant must be known before route models are looked up.
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveTenant::class);
        $middleware->preventRequestForgery(except: ['webhooks/*']);
        $middleware->redirectGuestsTo('/login');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->dontReport(UserError::class);
        $exceptions->report(function (Throwable $e): void {
            ErrorLog::record($e);
        });
        $exceptions->render(fn (NotFoundHttpException $e, Request $request) => $request->is('api/*') && $e->getPrevious() instanceof ModelNotFoundException ? response()->json(['message' => 'This was not found. It may have been deleted.'], 404) : null);
        $exceptions->render(fn (UserError $e) => response()->json(['message' => $e->getMessage()], 422));
    })->create();
