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
        then: function (): void {
            // Billing surface (Stripe Checkout, portal, webhook). Lives in
            // its own file so routes/web.php stays product-shaped and the
            // webhook is CSRF-exempt without a global middleware exception.
            require __DIR__.'/../routes/billing.php';
        },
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

        // Sentry — ship real exceptions to the error monitor. Registered
        // first so the dedup rules below (which short-circuit via return
        // early patterns in their own closures) still get their turn, and
        // the native Laravel log channel still receives everything.
        //
        // Noisy exceptions are filtered out: 404s, unauthed owner-route
        // hits, and normal form validation would otherwise burn through
        // the free Sentry quota (5k events/mo) within hours.
        //
        // When SENTRY_LARAVEL_DSN is blank the service provider never
        // binds 'sentry', so the guard below just no-ops locally.
        if (app()->bound('sentry')) {
            $exceptions->reportable(function (\Throwable $e) {
                $skip = $e instanceof \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
                    || $e instanceof \Illuminate\Auth\AuthenticationException
                    || $e instanceof \Illuminate\Validation\ValidationException;
                if (! $skip) {
                    app('sentry')->captureException($e);
                }
            });
        }

        // Diagnostic logger — every 405 Method Not Allowed on this app
        // writes the method / URL / referrer / UA to storage/logs so
        // we can see exactly which form or wire action is POSTing to
        // a GET-only route.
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

        // Defensive 405 renderer: when a POST hits a GET-only route (e.g.
        // Livewire JS fails to boot and a wire:click button submits as a
        // native form POST to the current URL), redirect the user to GET
        // of the same path instead of showing Symfony's raw error page.
        // The reportable handler above still logs the incident so we can
        // see the pattern in laravel.log and chase the Livewire-not-booting
        // root cause separately.
        //
        // Skipped for /livewire/* paths (Livewire's own routes handle their
        // 405s internally) and for genuine API clients that expect JSON.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException $e, Request $request) {
            if ($request->is('livewire/*') || $request->expectsJson()) {
                return null; // fall through to default handler
            }
            $allowed = array_map('strtoupper', explode(',', (string) ($e->getHeaders()['Allow'] ?? '')));
            if (in_array('GET', $allowed, true)) {
                // Preserve query string on the redirect so URL-persisted
                // state (sport chips, filters) survives the bounce.
                return redirect()->to($request->fullUrl(), 303);
            }
            return null;
        });
    })->create();
