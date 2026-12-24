<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Erlaubte Rücksprungadressen
    |--------------------------------------------------------------------------
    |
    | Jede KI-Anwendung registriert sich beim Verbinden selbst. Nur Adressen
    | unter diesen Domains dürfen danach einen Zugangscode erhalten. Ein "*"
    | würde jede fremde Seite zulassen und gehört hier nicht hin.
    |
    */

    'redirect_domains' => [
        'https://claude.ai',
        'https://chatgpt.com',
    ],

    'custom_schemes' => [],

    'authorization_server' => null,

    // goods ist nur Server und ruft selbst keine fremden MCP-Server auf.
    'clients' => [],

];
