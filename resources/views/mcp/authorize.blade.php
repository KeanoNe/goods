@php
    // Der Name stammt von der Anwendung selbst und ist frei wählbar. Woran
    // man sie wirklich erkennt, ist die geprüfte Rücksprungadresse.
    $ziel = parse_url($request->query('redirect_uri', $client->redirect_uris[0] ?? ''), PHP_URL_HOST);
@endphp
<!DOCTYPE html>
<html lang="de">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title>Zugriff erlauben - {{ config('app.name', 'Laravel') }}</title>

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        @vite('resources/css/app.css')
    </head>
    <body class="font-sans antialiased">
        <main class="min-h-screen flex flex-col items-center justify-center bg-gray-100 px-4 py-6">
            <div class="w-full sm:max-w-md bg-white px-6 py-6 shadow-md rounded-lg">
                <h1 class="text-lg font-semibold text-gray-900 break-words">
                    {{ $client->name }} mit {{ config('app.name') }} verbinden?
                </h1>

                <dl class="mt-4 space-y-2 text-sm">
                    <div>
                        <dt class="text-gray-500">Angemeldet als</dt>
                        <dd class="text-gray-900 break-all">{{ $user->email }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">Zugang geht an</dt>
                        <dd class="font-medium text-gray-900 break-all">{{ $ziel }}</dd>
                    </div>
                </dl>

                @if ($user->mcp_access->darfLesen())
                    <p class="mt-4 text-sm text-gray-600">Die Anwendung darf in Ihrem Namen:</p>
                    <ul class="mt-1 list-disc ps-5 text-sm text-gray-600">
                        <li>Artikel, Lagerplätze, Bestände, Bewegungen und Preise lesen</li>
                        @if ($user->mcp_access->darfBuchen())
                            <li>Zugänge, Abgänge und Korrekturen buchen</li>
                        @endif
                    </ul>
                    <p class="mt-3 text-sm text-gray-600">
                        Abgefragte Daten werden an den Anbieter der Anwendung übertragen. Trennen können Sie die Verbindung jederzeit in Ihrem Profil.
                    </p>
                @else
                    <p class="mt-4 rounded-md bg-red-50 p-3 text-sm text-red-700">
                        Für Ihr Benutzerkonto ist der KI-Zugang nicht freigeschaltet.
                    </p>
                @endif

                <div class="mt-6 flex justify-end gap-3">
                    <form method="POST" action="{{ route('passport.authorizations.deny') }}">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="state" value="{{ $request->query('state') }}">
                        <input type="hidden" name="client_id" value="{{ $client->id }}">
                        <input type="hidden" name="auth_token" value="{{ $authToken }}">
                        <button type="submit" class="inline-flex cursor-pointer items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-xs hover:bg-gray-50">
                            Abbrechen
                        </button>
                    </form>

                    @if ($user->mcp_access->darfLesen())
                        <form method="POST" action="{{ route('passport.authorizations.approve') }}">
                            @csrf
                            <input type="hidden" name="state" value="{{ $request->query('state') }}">
                            <input type="hidden" name="client_id" value="{{ $client->id }}">
                            <input type="hidden" name="auth_token" value="{{ $authToken }}">
                            <button type="submit" class="inline-flex cursor-pointer items-center rounded-md border border-transparent bg-gray-800 px-4 py-2 text-xs font-semibold uppercase tracking-widest text-white hover:bg-gray-700">
                                Erlauben
                            </button>
                        </form>
                    @endif
                </div>
            </div>
        </main>
    </body>
</html>
