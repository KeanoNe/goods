<?php

namespace App\Mcp\Tools;

use App\Models\Article;
use App\Models\Stock;
use App\Models\Supplier;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('artikel_anzeigen')]
#[Title('Artikel anzeigen')]
#[Description('Zeigt einen Artikel mit Bestand je Lagerplatz sowie Lieferanten und Einkaufspreisen. Die artikel_id liefert artikel_suchen.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class ArtikelAnzeigenTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'artikel_id' => ['required', 'integer'],
        ]);

        $article = Article::with(['stocks.storageLocation.shelf.rack.warehouse', 'suppliers'])
            ->find($validated['artikel_id']);

        if ($article === null) {
            return Response::error('Diesen Artikel gibt es nicht. Bitte mit artikel_suchen nachsehen.');
        }

        $bestand = (int) $article->stocks->sum('quantity');

        return Response::structured([
            'artikel_id' => $article->id,
            'name' => $article->name,
            'beschreibung' => $article->description,
            'sku' => $article->sku,
            'barcode' => $article->barcode,
            'bestand' => $bestand,
            'mindestbestand' => $article->minimum_stock,
            'unter_mindestbestand' => $bestand < $article->minimum_stock,
            // Bestände auf gelöschten Lagerplätzen zählen im Gesamtbestand
            // mit, lassen sich aber nicht mehr buchen.
            'lagerplaetze' => $article->stocks->map(fn (Stock $stock) => [
                'lagerplatz_id' => $stock->storage_location_id,
                'lagerplatz' => $stock->storageLocation?->pfad() ?? 'Gelöschter Lagerplatz',
                'menge' => $stock->quantity,
            ])->all(),
            'lieferanten' => $article->suppliers->map(fn (Supplier $supplier) => [
                'lieferant_id' => $supplier->id,
                'name' => $supplier->name,
                'stueckpreis_eur' => (float) $supplier->pivot->price,
                'standard' => (bool) $supplier->pivot->is_default,
            ])->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'artikel_id' => $schema->integer()->description('ID des Artikels.')->required(),
        ];
    }
}
