<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\BuchtBestand;
use App\Models\Article;
use App\Models\StorageLocation;
use App\Rules\ZugeordneterLieferant;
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

#[Name('bestand_buchen')]
#[Title('Zugang oder Abgang buchen')]
#[Description('Bucht einen Zugang oder Abgang auf einem Lagerplatz, dem der Artikel bereits zugeordnet ist. Verändert den Bestand. Nur aufrufen, wenn der Benutzer die Buchung ausdrücklich verlangt.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsIdempotent]
#[IsOpenWorld(false)]
class BestandBuchenTool extends Tool
{
    use BuchtBestand;

    public function handle(Request $request, BestandsbuchungService $buchungen): ResponseFactory
    {
        $validated = $request->validate([
            ...$this->gemeinsameRegeln($request),
            'richtung' => ['required', 'in:zugang,abgang'],
            'menge' => ['required', 'integer', 'min:1', 'max:1000000'],
            'lieferant_id' => ['nullable', 'integer', new ZugeordneterLieferant($request->get('artikel_id'))],
        ], $this->meldungen());

        $article = Article::findOrFail($validated['artikel_id']);
        $lagerplatz = StorageLocation::with('shelf.rack.warehouse')->findOrFail($validated['lagerplatz_id']);

        $ergebnis = $buchungen->buchen(
            user: $request->user(),
            article: $article,
            storageLocation: $lagerplatz,
            typ: $validated['richtung'] === 'zugang' ? 'in' : 'out',
            menge: (int) $validated['menge'],
            supplierId: isset($validated['lieferant_id']) ? (int) $validated['lieferant_id'] : null,
            notiz: $validated['notiz'] ?? null,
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
            'richtung' => $schema->string()->enum(['zugang', 'abgang'])->description('zugang erhöht den Bestand, abgang verringert ihn.')->required(),
            'menge' => $schema->integer()->description('Stückzahl, immer positiv.')->min(1)->max(1000000)->required(),
            'lieferant_id' => $schema->integer()->description('Lieferant der Ware, muss dem Artikel zugeordnet sein. Der Stückpreis kommt aus goods. Weglassen, wenn unbekannt.'),
        ];
    }
}
