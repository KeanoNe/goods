<?php

namespace App\Enums;

/**
 * Legt fest, was ein Benutzer über Claude oder ChatGPT in goods tun darf.
 */
enum McpZugriff: string
{
    case Kein = 'none';
    case Lesen = 'read';
    case Buchen = 'write';

    public function darfLesen(): bool
    {
        return $this !== self::Kein;
    }

    public function darfBuchen(): bool
    {
        return $this === self::Buchen;
    }

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Kein => 'Kein Zugang',
            self::Lesen => 'Lesen',
            self::Buchen => 'Lesen und Buchen',
        };
    }
}
