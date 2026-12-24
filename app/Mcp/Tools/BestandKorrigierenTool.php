<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\BuchtBestand;
use App\Models\Article;
use App\Models\StorageLocation;
use App\Services\BestandsbuchungService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('bestand_korrigieren')]
#[Title('Bestand korrigieren')]
#[Description('Setzt den Bestand eines Artikels auf einem Lagerplatz auf den gezählten Wert, zum Beispiel nach einer Inventur. Für Warenein- und -ausgänge stattdessen bestand_buchen verwenden. Nur aufrufen, wenn der Benutzer die Korrektur ausdrücklich verlangt.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class BestandKorrigierenTool extends Tool
{
    use BuchtBestand;

    public function handle(Request $request, BestandsbuchungService $buchungen): ResponseFactory
    {
        $validated = $request->validate([
            ...$this->gemeinsameRegeln($request),
            'erwarteter_bestand' => ['required', 'integer', 'min:0', 'max:100000000'],
            'neuer_bestand' => ['required', 'integer', 'min:0', 'max:100000000'],
        ], $this->meldungen());

        $article = Article::findOrFail($validated['artikel_id']);
        $lagerplatz = StorageLocation::with('shelf.rack.warehouse')->findOrFail($validated['lagerplatz_id']);

        $ergebnis = $buchungen->korrigieren(
            user: $request->user(),
            article: $article,
            storageLocation: $lagerplatz,
            neuerBestand: (int) $validated['neuer_bestand'],
            erwarteterBestand: (int) $validated['erwarteter_bestand'],
            notiz: $validated['notiz'] ?? 'Bestandskorrektur',
            vorgang: $this->vorgang($request, $validated['vorgangs_id']),
        );

        return $this->antwort($article, $lagerplatz, $ergebnis);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->gemeinsamesSchema($schema),
            'erwarteter_bestand' => $schema->integer()->description('Bestand, den artikel_anzeigen gerade für diesen Lagerplatz gemeldet hat. Weicht er ab, wird nichts gebucht.')->min(0)->required(),
            'neuer_bestand' => $schema->integer()->description('Tatsächlich gezählte Stückzahl.')->min(0)->required(),
        ];
    }
}
