<?php

use App\Console\Commands\DemoSeed;
use App\Domains\Documents\Console\Commands\BackfillDocumentCategories;
use App\Domains\Documents\Console\Commands\DispatchDocumentAlerts;
use App\Domains\Identity\Console\Commands\AuditLegacySessions;
use App\Domains\Identity\Console\Commands\AuditLegacyTokens;
use App\Domains\Identity\Console\Commands\CreateAdminTest;
use App\Domains\Identity\Console\Commands\PurgeSecurityEvents;
use App\Http\Middleware\EnsureAccessTokenDeviceIsActive;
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
    ->withCommands([
        DemoSeed::class,
        CreateAdminTest::class,
        PurgeSecurityEvents::class,
        AuditLegacyTokens::class,
        AuditLegacySessions::class,
        BackfillDocumentCategories::class,
        DispatchDocumentAlerts::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'active.device' => EnsureAccessTokenDeviceIsActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
