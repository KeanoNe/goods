<?php

namespace App\Http\Controllers;

use App\Services\McpVerbindungService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class McpVerbindungController extends Controller
{
    /**
     * Trennt eine KI-Anwendung vom eigenen Benutzerkonto.
     */
    public function destroy(Request $request, string $client, McpVerbindungService $verbindungen): RedirectResponse
    {
        $verbindungen->trennen($request->user(), $client);

        return back()->with('message', 'Verbindung erfolgreich getrennt.');
    }
}
