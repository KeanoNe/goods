<?php

namespace App\Rules;

use App\Models\Supplier;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

/**
 * Lässt nur Lieferanten zu, die dem Artikel zugeordnet und nicht gelöscht sind.
 */
class ZugeordneterLieferant implements ValidationRule
{
    public function __construct(private readonly mixed $artikelId) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $istZugeordnet = DB::table('article_supplier')
            ->where('article_id', $this->artikelId)
            ->where('supplier_id', $value)
            ->exists();

        if (! $istZugeordnet) {
            $fail('Der gewählte Lieferant ist diesem Artikel nicht zugeordnet.');

            return;
        }

        // Die Pivot-Zuordnung bleibt beim Soft-Delete des Lieferanten
        // bestehen, deshalb muss der Lieferant selbst zusätzlich geprüft
        // werden.
        if (Supplier::onlyTrashed()->whereKey($value)->exists()) {
            $fail('Der gewählte Lieferant wurde in den Papierkorb verschoben und kann nicht mehr gebucht werden.');
        }
    }
}
