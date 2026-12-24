<?php

namespace App\Mcp\Tools;

use App\Models\Stock;
use App\Models\StorageLocation;
use Illuminate\Contracts\Database\Eloquent\Builder;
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

#[Name('lagerplatz_anzeigen')]
#[Title('Lagerplatz anzeigen')]
#[Description('Zeigt, welche Artikel in welcher Menge auf einem Lagerplatz liegen. Die lagerplatz_id steht auch im QR-Code am Lagerplatz.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class LagerplatzAnzeigenTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'lagerplatz_id' => ['required', 'integer'],
        ]);

        $lagerplatz = StorageLocation::with([
            'shelf.rack.warehouse',
            // Nur Bestände, deren Artikel nicht gelöscht ist
            'stocks' => fn (Builder $query) => $query->whereHas('article'),
            'stocks.article',
        ])->find($validated['lagerplatz_id']);

        if ($lagerplatz === null) {
            return Response::error('Diesen Lagerplatz gibt es nicht. Bitte mit lagerplaetze_suchen nachsehen.');
        }

        return Response::structured([
            'lagerplatz_id' => $lagerplatz->id,
            'lagerplatz' => $lagerplatz->pfad(),
            'artikel' => $lagerplatz->stocks->map(fn (Stock $stock) => [
                'artikel_id' => $stock->article->id,
                'name' => $stock->article->name,
                'sku' => $stock->article->sku,
                'menge' => $stock->quantity,
            ])->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'lagerplatz_id' => $schema->integer()->description('ID des Lagerplatzes.')->required(),
        ];
    }
}
