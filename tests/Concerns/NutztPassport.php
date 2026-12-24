<?php

namespace Tests\Concerns;

use App\Enums\McpZugriff;
use App\Models\User;

trait NutztPassport
{
    /** @var array{privat: string, oeffentlich: string}|null */
    private static ?array $schluessel = null;

    /**
     * Passport braucht ein Schlüsselpaar. Die Tests erzeugen ein eigenes und
     * sind damit unabhängig von Dateien in storage/.
     */
    protected function passportSchluesselSetzen(): void
    {
        if (self::$schluessel === null) {
            $paar = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($paar, $privat);

            self::$schluessel = ['privat' => $privat, 'oeffentlich' => openssl_pkey_get_details($paar)['key']];
        }

        config([
            'passport.private_key' => self::$schluessel['privat'],
            'passport.public_key' => self::$schluessel['oeffentlich'],
        ]);
    }

    protected function benutzer(McpZugriff $zugriff): User
    {
        $user = User::factory()->create();
        $user->forceFill(['mcp_access' => $zugriff])->save();

        return $user;
    }
}
