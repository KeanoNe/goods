<?php

namespace App\Mcp\Tools;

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

#[Name('lagerplaetze_suchen')]
#[Title('Lagerplätze suchen')]
#[Description('Sucht Lagerplätze nach dem Namen von Lager, Regal, Fach oder Platz. Ohne Suchbegriff werden alle Lagerplätze aufgelistet.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class LagerplaetzeSuchenTool extends Tool
{
    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'suche' => ['nullable', 'string', 'max:100'],
            'seite' => ['nullable', 'integer', 'min:1'],
            'pro_seite' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $lagerplaetze = StorageLocation::with('shelf.rack.warehouse')
            ->tap(fn (Builder $query) => $this->filtereNachSuche($query, $validated['suche'] ?? ''))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(perPage: $validated['pro_seite'] ?? 25, page: $validated['seite'] ?? 1);

        return Response::structured([
            'treffer_gesamt' => $lagerplaetze->total(),
            'seite' => $lagerplaetze->currentPage(),
            'seiten_gesamt' => $lagerplaetze->lastPage(),
            'lagerplaetze' => $lagerplaetze->getCollection()->map(fn (StorageLocation $lagerplatz) => [
                'lagerplatz_id' => $lagerplatz->id,
                'lagerplatz' => $lagerplatz->pfad(),
            ])->all(),
        ]);
    }

    /**
     * Jedes Wort muss auf irgendeiner Ebene vorkommen, damit auch
     * "Halle 2 Regal A" den passenden Platz findet.
     */
    private function filtereNachSuche(Builder $query, string $suche): void
    {
        foreach (preg_split('/\s+/', trim($suche), flags: PREG_SPLIT_NO_EMPTY) as $wort) {
            $muster = '%'.addcslashes($wort, '%_\\').'%';

            $query->where(fn (Builder $query) => $query
                ->where('name', 'like', $muster)
                ->orWhereRelation('shelf', 'name', 'like', $muster)
                ->orWhereRelation('shelf.rack', 'name', 'like', $muster)
                ->orWhereRelation('shelf.rack.warehouse', 'name', 'like', $muster));
        }
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'suche' => $schema->string()->description('Suchbegriff. Mehrere Wörter müssen alle vorkommen.')->max(100),
            'seite' => $schema->integer()->description('Seitenzahl, beginnt bei 1.')->min(1),
            'pro_seite' => $schema->integer()->description('Treffer je Seite, Standard 25.')->min(1)->max(100),
        ];
    }
}
