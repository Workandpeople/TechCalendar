<?php

use App\Http\Middleware\AuthenticateMobileToken;
use App\Http\Middleware\MeasureRequestPerformance;
use App\Http\Middleware\RequireChangedInternalPassword;
use App\Http\Middleware\RestrictExternalAccounts;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(MeasureRequestPerformance::class);
        $middleware->web(append: [
            RestrictExternalAccounts::class,
            RequireChangedInternalPassword::class,
        ]);
        $middleware->alias([
            'mobile.token' => AuthenticateMobileToken::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
