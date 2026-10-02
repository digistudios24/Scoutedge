<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

// Some shared hosts (Hostinger's CloudLinux, for one) blank out
// PHP's unserialize_callback_func, so unserialize() never triggers
// composer's autoloader. Every cached DTO deserializes into
// __PHP_Incomplete_Class and the /today slate 500s. Force the callback
// back to spl_autoload_call — the platform default — before anything
// else in the bootstrap runs.
ini_set('unserialize_callback_func', 'spl_autoload_call');

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'owner' => \App\Http\Middleware\EnsureUserIsOwner::class,
            'subscriber.active' => \App\Http\Middleware\EnsureUserIsSubscriberActive::class,
            'register.open' => \App\Http\Middleware\EnsureRegistrationIsOpen::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Diagnostic logger — every 405 Method Not Allowed on this app
        // writes the method / URL / referrer / UA to storage/logs so
        // we can see exactly which form or wire action is POSTing to
        // a GET-only route. Logs loudly then re-throws so the normal
        // 405 response path still fires.
        $exceptions->reportable(function (\Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException $e) {
            $r = request();
            \Log::warning('405 Method Not Allowed', [
                'method'     => $r->method(),
                'url'        => $r->fullUrl(),
                'path'       => $r->path(),
                'referrer'   => $r->headers->get('referer'),
                'ua'         => substr((string) $r->headers->get('user-agent'), 0, 160),
                'allow'      => $e->getHeaders()['Allow'] ?? null,
                'is_livewire' => $r->headers->get('x-livewire') !== null,
            ]);
        });
    })->create();
