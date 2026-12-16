<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Pointeuses ZKTeco (ADMS) : chemins /iclock/* imposés par les appareils.
            \Illuminate\Support\Facades\Route::group([], base_path('routes/iclock.php'));
            // API publique (3.3) : clés d'API des sociétés.
            \Illuminate\Support\Facades\Route::group([], base_path('routes/public-api.php'));
        },
    )
    ->withCommands([
        \App\Console\Commands\ResetProductionDemoData::class,
    ])
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => ['api', 'auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Authentification SPA par cookie (Sanctum) : opt-in, voir config/sanctum.php « spa_cookie ».
        if ((bool) env('SANCTUM_SPA_COOKIE', false)) {
            $middleware->statefulApi();
        }

        // Langue des PDF et libellés : celle de l'interface (en-tête X-Locale), français par défaut.
        $middleware->api(prepend: [\App\Http\Middleware\SetRequestLocale::class]);

        $middleware->alias([
            'permission' => \App\Http\Middleware\EnsurePermission::class,
            'company.active' => \App\Http\Middleware\EnsureCompanyIsActive::class,
            'idempotent' => \App\Http\Middleware\IdempotentRequest::class,
            'api.key' => \App\Http\Middleware\AuthenticateApiKey::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
