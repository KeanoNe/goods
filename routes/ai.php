<?php

use App\Http\Middleware\PruefeMcpZugriff;
use App\Mcp\Servers\GoodsServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// Die Registrierung ist laut MCP-Spezifikation öffentlich, deshalb begrenzt.
Route::middleware('throttle:mcp-oauth')->group(function () {
    Mcp::oauthRoutes();
});

Mcp::web('/mcp', GoodsServer::class)
    ->middleware(['auth:api', 'throttle:mcp', PruefeMcpZugriff::class])
    ->name('mcp');
