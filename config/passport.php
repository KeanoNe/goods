<?php

use App\Http\Middleware\SeiteVollstaendigLaden;

return [

    /*
    |--------------------------------------------------------------------------
    | Passport Guard
    |--------------------------------------------------------------------------
    |
    | Mit diesem Guard meldet sich der Benutzer an, bevor er einer
    | KI-Anwendung den Zugang erlaubt. Es ist die normale goods-Anmeldung.
    |
    */

    'guard' => 'web',

    'middleware' => [SeiteVollstaendigLaden::class],

    /*
    |--------------------------------------------------------------------------
    | Schlüssel
    |--------------------------------------------------------------------------
    |
    | Ohne diese Werte liest Passport storage/oauth-private.key und
    | storage/oauth-public.key, erzeugt mit "php artisan passport:keys".
    |
    */

    'private_key' => env('PASSPORT_PRIVATE_KEY'),

    'public_key' => env('PASSPORT_PUBLIC_KEY'),

    'connection' => env('PASSPORT_CONNECTION'),

];
