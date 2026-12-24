<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lässt den Browser eine Seite außerhalb der SPA vollständig laden.
 *
 * Nach dem Login leitet Fortify auf die OAuth-Freigabe weiter. Inertia folgt
 * dieser Weiterleitung per XHR und zeigte die Freigabeseite in einem Overlay,
 * aus dem der Rücksprung zu Claude oder ChatGPT nicht funktioniert.
 */
class SeiteVollstaendigLaden
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && $request->hasHeader('X-Inertia')) {
            return Inertia::location($request->fullUrl());
        }

        return $next($request);
    }
}
