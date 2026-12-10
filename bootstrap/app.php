<?php

use App\Exceptions\ErroresDeApi;
use App\Http\Middleware\AuditarAccesoDatosPersonales;
use App\Http\Middleware\CabecerasDeSeguridad;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\ExigeCambioDePassword;
use App\Http\Middleware\SoloModoDemo;
use App\Http\Middleware\SoloModoReal;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Detrás del balanceador de Render/AWS: respeta X-Forwarded-* para generar URLs https.
        $middleware->trustProxies(at: '*');

        $middleware->throttleApi();
        $middleware->api(append: [CabecerasDeSeguridad::class]);

        $middleware->alias([
            'role' => EnsureUserHasRole::class,
            'active' => EnsureUserIsActive::class,
            'demo' => SoloModoDemo::class,
            'real' => SoloModoReal::class,
            'cambio' => ExigeCambioDePassword::class,
            'auditar' => AuditarAccesoDatosPersonales::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->render(
            fn (Throwable $e, Request $request) => $request->is('api/*') ? ErroresDeApi::responder($e) : null
        );
    })->create();
