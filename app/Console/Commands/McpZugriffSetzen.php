<?php

namespace App\Console\Commands;

use App\Enums\McpZugriff;
use App\Models\User;
use Illuminate\Console\Command;

class McpZugriffSetzen extends Command
{
    protected $signature = 'mcp:zugriff
        {email? : E-Mail-Adresse des Benutzers, ohne Angabe werden alle Benutzer aufgelistet}
        {stufe? : none (kein Zugang), read (lesen) oder write (lesen und buchen)}';

    protected $description = 'Zeigt oder setzt, was ein Benutzer über Claude und ChatGPT darf';

    public function handle(): int
    {
        if ($this->argument('email') === null) {
            $this->table(['E-Mail', 'KI-Zugang'], User::orderBy('email')->get()->map(
                fn (User $user) => [$user->email, $user->mcp_access->bezeichnung()]
            ));

            return self::SUCCESS;
        }

        $user = User::where('email', $this->argument('email'))->first();

        if ($user === null) {
            $this->error('Diesen Benutzer gibt es nicht.');

            return self::FAILURE;
        }

        if ($this->argument('stufe') === null) {
            $this->info("{$user->email}: {$user->mcp_access->bezeichnung()}");

            return self::SUCCESS;
        }

        $stufe = McpZugriff::tryFrom($this->argument('stufe'));

        if ($stufe === null) {
            $this->error('Unbekannte Stufe. Erlaubt sind: '.implode(', ', array_column(McpZugriff::cases(), 'value')));

            return self::FAILURE;
        }

        $user->forceFill(['mcp_access' => $stufe])->save();

        $this->info("{$user->email}: {$stufe->bezeichnung()}");

        return self::SUCCESS;
    }
}
