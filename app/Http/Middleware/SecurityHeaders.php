<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Tells the browser to run only the app's own code and never to show the app inside another site. */
class SecurityHeaders
{
    // Product photos come from the shops themselves, so pictures may be loaded from anywhere.
    private const POLICY = "default-src 'self'; img-src 'self' https: http: data: blob:; font-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

    public function __construct(private readonly Vite $vite) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->add(['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'strict-origin-when-cross-origin', 'Permissions-Policy' => 'camera=(), microphone=(self), geolocation=()']);
        // The Vite development server runs on another port and needs inline code.
        if (! $this->vite->isRunningHot()) {
            $response->headers->set('Content-Security-Policy', self::POLICY);
        }
        if ($request->isSecure() && app()->isProduction()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
