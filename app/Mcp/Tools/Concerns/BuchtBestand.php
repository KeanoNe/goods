<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Article;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * Gemeinsame Teile der Werkzeuge, die den Bestand verändern.
 */
trait BuchtBestand
{
    /**
     * Ohne Buchungsrecht erscheint das Werkzeug weder in der Liste noch
     * lässt es sich aufrufen.
     */
    public function shouldRegister(Request $request): bool
    {
        return $request->user()?->mcp_access->darfBuchen() ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function gemeinsameRegeln(Request $request): array
    {
        return [
            'artikel_id' => ['bail', 'required', 'integer', Rule::exists('articles', 'id')->withoutTrashed()],
            'lagerplatz_id' => [
                'bail',
                'required',
                'integer',
                Rule::exists('storage_locations', 'id')->withoutTrashed(),
                // Wie in der Weboberfläche nur auf zugeordnete Plätze buchen.
                // Sonst legte ein Irrtum der KI still eine Zuordnung an.
                Rule::exists('stocks', 'storage_location_id')->where('article_id', $request->get('artikel_id')),
            ],
            'vorgangs_id' => ['required', 'uuid'],
            'notiz' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function meldungen(): array
    {
        return [
            'artikel_id.exists' => 'Diesen Artikel gibt es nicht. Bitte mit artikel_suchen nachsehen.',
            'lagerplatz_id.exists' => 'Der Artikel ist diesem Lagerplatz nicht zugeordnet oder den Lagerplatz gibt es nicht. Mögliche Plätze zeigt artikel_anzeigen. Neue Zuordnungen legt der Benutzer in goods an.',
            'vorgangs_id.uuid' => 'Die vorgangs_id muss eine UUID sein.',
        ];
    }

    /**
     * @return array{schluessel: string, client: string}
     */
    private function vorgang(Request $request, string $vorgangsId): array
    {
        return [
            'schluessel' => strtolower($vorgangsId),
            'client' => $request->user()->currentAccessToken()?->client?->name ?? 'KI-Anwendung',
        ];
    }

    /**
     * @param  array{movement: ?StockMovement, bestand: int, wiederholt: bool}  $ergebnis
     */
    private function antwort(Article $article, StorageLocation $lagerplatz, array $ergebnis): ResponseFactory
    {
        $gesamtbestand = (int) $article->stocks()->sum('quantity');

        return Response::structured([
            'meldung' => match (true) {
                $ergebnis['wiederholt'] => 'Diese vorgangs_id wurde bereits gebucht. Es wurde nichts erneut gebucht. Soll noch einmal gebucht werden, eine neue UUID verwenden.',
                $ergebnis['movement'] === null => 'Der Bestand stimmt bereits. Es war keine Buchung nötig.',
                default => 'Gebucht.',
            },
            'neu_gebucht' => ! $ergebnis['wiederholt'] && $ergebnis['movement'] !== null,
            'bewegung_id' => $ergebnis['movement']?->id,
            'artikel' => $article->name,
            'lagerplatz' => $lagerplatz->pfad(),
            'bestand_lagerplatz' => $ergebnis['bestand'],
            'bestand_gesamt' => $gesamtbestand,
            'mindestbestand' => $article->minimum_stock,
            'unter_mindestbestand' => $gesamtbestand < $article->minimum_stock,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    private function gemeinsamesSchema(JsonSchema $schema): array
    {
        return [
            'artikel_id' => $schema->integer()->description('ID des Artikels aus artikel_suchen.')->required(),
            'lagerplatz_id' => $schema->integer()->description('ID des Lagerplatzes aus artikel_anzeigen.')->required(),
            'vorgangs_id' => $schema->string()->format('uuid')->description('Neue zufällige UUID für jede Buchung. Nur beim Wiederholen eines fehlgeschlagenen Aufrufs dieselbe UUID senden.')->required(),
            'notiz' => $schema->string()->description('Notiz für das Bewegungsjournal.')->max(1000),
        ];
    }
}
