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
    })->create();
