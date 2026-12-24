<?php

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use League\OAuth2\Server\Exception\OAuthServerException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        //
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Claude und ChatGPT erkennen am Status 401, dass sie sich anmelden
        // müssen. Eine Weiterleitung auf die Login-Seite verstehen sie nicht.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('mcp') || $request->expectsJson()
        );

        // Code 9 heißt abgelaufenes oder widerrufenes Token. Das passiert
        // stündlich vor jeder Erneuerung und gehört nicht ins Fehlerlog.
        $exceptions->dontReportWhen(
            fn (Throwable $e) => $e instanceof OAuthServerException && $e->getCode() === 9
        );
    })->create();
