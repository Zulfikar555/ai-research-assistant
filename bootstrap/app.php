<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // EthioDeploy (and any TLS-terminating proxy): HTTPS ends at
        // the platform's proxy, so trust its X-Forwarded-* headers or
        // route() builds http:// URLs and HTTPS redirects can loop.
        $middleware->trustProxies(at: '*');

        // Telegram cannot send a CSRF token; the webhook authenticates
        // with its own secret header instead (see TelegramWebhookController).
        $middleware->validateCsrfTokens(except: [
            '/telegram/webhook',
        ]);

        $middleware->web(append: [
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
