<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sperrt den MCP-Server für Benutzer ohne KI-Zugang.
 *
 * Geprüft wird bei jedem Aufruf. Ein Entzug wirkt dadurch sofort, auch wenn
 * die KI-Anwendung noch ein gültiges Token besitzt.
 */
class PruefeMcpZugriff
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->mcp_access->darfLesen()) {
            return response()->json([
                'message' => 'Für dieses Benutzerkonto ist der KI-Zugang nicht freigeschaltet.',
            ], 403);
        }

        return $next($request);
    }
}
