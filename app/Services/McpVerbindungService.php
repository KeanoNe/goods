<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Laravel\Passport\Token;

/**
 * Verbindungen eines Benutzers zu Claude, ChatGPT und Co.
 */
class McpVerbindungService
{
    /**
     * @return Collection<int, array{client_id: string, name: string, zuletzt_erneuert: string}>
     */
    public function aktive(User $user): Collection
    {
        return $user->tokens()
            ->with(['client', 'refreshToken'])
            ->where('revoked', false)
            ->latest()
            ->get()
            ->filter(fn (Token $token) => $this->istAktiv($token))
            ->unique('client_id')
            ->map(fn (Token $token) => [
                'client_id' => $token->client_id,
                'name' => $token->client->name,
                'zuletzt_erneuert' => $token->created_at->toIso8601String(),
            ])
            ->values();
    }

    public function trennen(User $user, string $clientId): void
    {
        $user->tokens()->with('refreshToken')->where('client_id', $clientId)->get()->each(function (Token $token) {
            $token->refreshToken?->revoke();
            $token->revoke();
        });
    }

    /**
     * Das Zugriffstoken gilt nur eine Stunde. Solange sich die Anwendung
     * damit ein neues holen kann, besteht die Verbindung weiter.
     */
    private function istAktiv(Token $token): bool
    {
        if ($token->expires_at?->isFuture()) {
            return true;
        }

        return $token->refreshToken !== null
            && ! $token->refreshToken->revoked
            && (bool) $token->refreshToken->expires_at?->isFuture();
    }
}
