<?php

namespace App\Services;

use App\Models\Article;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\User;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Einzige Stelle, an der Zugänge, Abgänge und Korrekturen gebucht werden.
 *
 * Weboberfläche und MCP-Server nutzen dieselben Methoden, damit Bestand und
 * Journal unabhängig vom Weg immer gemeinsam und unter Sperre geschrieben
 * werden.
 *
 * @phpstan-type Vorgang array{schluessel: string, client: string}
 * @phpstan-type Ergebnis array{movement: ?StockMovement, bestand: int, wiederholt: bool}
 */
class BestandsbuchungService
{
    /**
     * Bucht einen Zugang ('in') oder Abgang ('out').
     *
     * @param  'in'|'out'  $typ
     * @param  Vorgang|null  $vorgang  Nur bei Buchungen über den MCP-Server gesetzt
     * @return Ergebnis
     */
    public function buchen(
        User $user,
        Article $article,
        StorageLocation $storageLocation,
        string $typ,
        int $menge,
        ?int $supplierId = null,
        ?string $notiz = null,
        ?array $vorgang = null,
    ): array {
        $bewegung = [
            'article_id' => $article->id,
            'supplier_id' => $supplierId,
            'from_storage_location_id' => $typ === 'out' ? $storageLocation->id : null,
            'to_storage_location_id' => $typ === 'in' ? $storageLocation->id : null,
            'quantity' => $menge,
            'type' => $typ,
        ];

        return $this->nurEinmal($user, $storageLocation, $bewegung, $vorgang, function () use ($user, $article, $storageLocation, $typ, $menge, $supplierId, $notiz, $vorgang, $bewegung) {
            // Preis-Snapshot: der Stückpreis wird serverseitig aus der
            // Pivot-Tabelle gelesen, niemals aus der Anfrage übernommen.
            $stueckpreis = $supplierId === null ? null : DB::table('article_supplier')
                ->where('article_id', $article->id)
                ->where('supplier_id', $supplierId)
                ->value('price');

            // Hole oder erstelle den Stock-Eintrag
            $stock = Stock::firstOrCreate(
                [
                    'storage_location_id' => $storageLocation->id,
                    'article_id' => $article->id,
                ],
                ['quantity' => 0]
            );

            // Dieselbe Zeile gesperrt neu laden. firstOrCreate kann das
            // nicht, deshalb zweistufig. Ohne die Sperre lesen zwei
            // gleichzeitige Buchungen denselben Ausgangswert und
            // überschreiben sich gegenseitig: das Journal verbucht beide,
            // der Bestand bewegt sich nur einmal.
            $stock = Stock::whereKey($stock->getKey())->lockForUpdate()->firstOrFail();

            // Prüfe ob genug Bestand für Entnahme vorhanden ist
            if ($typ === 'out' && $stock->quantity < $menge) {
                throw ValidationException::withMessages([
                    'quantity' => ['Nicht genügend Bestand verfügbar. Aktueller Bestand: '.$stock->quantity],
                ]);
            }

            $neuerBestand = $typ === 'in'
                ? $stock->quantity + $menge
                : $stock->quantity - $menge;

            $stock->update(['quantity' => $neuerBestand]);

            return [
                'movement' => $this->journalisieren($user, $bewegung, $notiz, $vorgang, ['unit_price' => $stueckpreis]),
                'bestand' => $neuerBestand,
                'wiederholt' => false,
            ];
        });
    }

    /**
     * Setzt den Bestand eines Lagerplatzes auf den gezählten Wert.
     *
     * Mit $erwarteterBestand bricht die Korrektur ab, wenn sich der Bestand
     * seit dem Nachsehen geändert hat. Sonst überschriebe sie eine Buchung,
     * von der der Aufrufer nichts weiß.
     *
     * @param  Vorgang|null  $vorgang  Nur bei Buchungen über den MCP-Server gesetzt
     * @return Ergebnis
     */
    public function korrigieren(
        User $user,
        Article $article,
        StorageLocation $storageLocation,
        int $neuerBestand,
        ?int $erwarteterBestand = null,
        ?string $notiz = null,
        ?array $vorgang = null,
    ): array {
        $merkmale = $erwarteterBestand === null
            ? ['article_id' => $article->id, 'type' => 'correction']
            : $this->korrekturbewegung($article, $storageLocation, $neuerBestand - $erwarteterBestand);

        return $this->nurEinmal($user, $storageLocation, $merkmale, $vorgang, function () use ($user, $article, $storageLocation, $neuerBestand, $erwarteterBestand, $notiz, $vorgang) {
            // Bestandszeile erst innerhalb der Transaktion und gesperrt
            // laden, damit die alte Menge nicht unter einer gleichzeitigen
            // Buchung veraltet. Sonst passt die gebuchte Differenz nicht zur
            // tatsächlichen Änderung und ein gleichzeitiges Update würde
            // stillschweigend verworfen.
            $stock = Stock::where('article_id', $article->id)
                ->where('storage_location_id', $storageLocation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($erwarteterBestand !== null && $stock->quantity !== $erwarteterBestand) {
                throw ValidationException::withMessages([
                    'erwarteter_bestand' => ['Der Bestand hat sich geändert. Aktueller Bestand: '.$stock->quantity],
                ]);
            }

            $differenz = $neuerBestand - $stock->quantity;

            $stock->update(['quantity' => $neuerBestand]);

            return [
                // Ohne Mengenänderung gibt es nichts zu buchen.
                'movement' => $differenz === 0 ? null : $this->journalisieren(
                    $user,
                    $this->korrekturbewegung($article, $storageLocation, $differenz),
                    $notiz,
                    $vorgang,
                ),
                'bestand' => $neuerBestand,
                'wiederholt' => false,
            ];
        });
    }

    /**
     * @return array<string, int|string|null>
     */
    private function korrekturbewegung(Article $article, StorageLocation $storageLocation, int $differenz): array
    {
        return [
            'article_id' => $article->id,
            'from_storage_location_id' => $differenz < 0 ? $storageLocation->id : null,
            'to_storage_location_id' => $differenz > 0 ? $storageLocation->id : null,
            'quantity' => abs($differenz),
            'type' => 'correction',
        ];
    }

    /**
     * @param  array<string, int|string|null>  $bewegung
     * @param  Vorgang|null  $vorgang
     * @param  array<string, mixed>  $weitere
     */
    private function journalisieren(User $user, array $bewegung, ?string $notiz, ?array $vorgang, array $weitere = []): StockMovement
    {
        return StockMovement::create([
            ...$bewegung,
            ...$weitere,
            'notes' => $notiz,
            'user_id' => $user->id,
            'mcp_client' => $vorgang['client'] ?? null,
            'idempotency_key' => $vorgang['schluessel'] ?? null,
        ]);
    }

    /**
     * Führt eine Buchung in einer Transaktion aus und verhindert, dass
     * derselbe Vorgang doppelt gebucht wird.
     *
     * KI-Anwendungen wiederholen Aufrufe, wenn eine Antwort ausbleibt. Der
     * Vorgangsschlüssel macht die Wiederholung erkennbar. Den gleichzeitigen
     * Fall fängt der Unique-Index ab, die zweite Transaktion rollt dann
     * vollständig zurück. Hat die erste Buchung den Bestand schon verändert,
     * scheitert die zweite bereits an der Bestandsprüfung.
     *
     * @param  array<string, int|string|null>  $merkmale
     * @param  Vorgang|null  $vorgang
     * @param  Closure(): Ergebnis  $buchung
     * @return Ergebnis
     */
    private function nurEinmal(User $user, StorageLocation $storageLocation, array $merkmale, ?array $vorgang, Closure $buchung): array
    {
        if ($vorgang === null) {
            return DB::transaction($buchung);
        }

        $vorhandene = $this->bereitsGebucht($user, $merkmale, $vorgang);

        if ($vorhandene === null) {
            try {
                return DB::transaction($buchung);
            } catch (UniqueConstraintViolationException|ValidationException $e) {
                $vorhandene = $this->bereitsGebucht($user, $merkmale, $vorgang) ?? throw $e;
            }
        }

        return [
            'movement' => $vorhandene,
            'bestand' => (int) Stock::where('article_id', $vorhandene->article_id)
                ->where('storage_location_id', $storageLocation->id)
                ->value('quantity'),
            'wiederholt' => true,
        ];
    }

    /**
     * @param  array<string, int|string|null>  $merkmale
     * @param  Vorgang  $vorgang
     */
    private function bereitsGebucht(User $user, array $merkmale, array $vorgang): ?StockMovement
    {
        $bewegung = StockMovement::where('user_id', $user->id)
            ->where('idempotency_key', $vorgang['schluessel'])
            ->first();

        if ($bewegung === null) {
            return null;
        }

        foreach ($merkmale as $feld => $wert) {
            if ($bewegung->getAttribute($feld) !== $wert) {
                throw ValidationException::withMessages([
                    'vorgangs_id' => ['Diese vorgangs_id gehört bereits zu einer anderen Buchung. Es wurde nichts gebucht. Für eine neue Buchung eine neue UUID verwenden.'],
                ]);
            }
        }

        return $bewegung;
    }
}
