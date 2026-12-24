<?php

namespace App\Mcp\Tools;

use App\Models\StockMovement;
use App\Models\StorageLocation;
use Carbon\CarbonImmutable;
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

/**
 * Gibt bewusst weder den buchenden Benutzer noch die Notiz aus. Beides kann
 * Namen von Mitarbeitern enthalten und verlässt goods deshalb nicht.
 */
#[Name('bewegungen_auflisten')]
#[Title('Bestandsbewegungen auflisten')]
#[Description('Listet Zugänge, Abgänge, Umlagerungen und Korrekturen auf, neueste zuerst. Filterbar nach Artikel, Lagerplatz, Art und Zeitraum.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class BewegungenAuflistenTool extends Tool
{
    private const ARTEN = [
        'zugang' => 'in',
        'abgang' => 'out',
        'umlagerung' => 'transfer',
        'korrektur' => 'correction',
    ];

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'artikel_id' => ['nullable', 'integer'],
            'lagerplatz_id' => ['nullable', 'integer'],
            'art' => ['nullable', 'in:'.implode(',', array_keys(self::ARTEN))],
            'von' => ['nullable', 'date_format:Y-m-d'],
            'bis' => ['nullable', 'date_format:Y-m-d'],
            'seite' => ['nullable', 'integer', 'min:1'],
            'pro_seite' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $mitGeloeschten = fn (Builder $query) => $query->withTrashed();

        $bewegungen = StockMovement::query()
            ->with([
                'article' => $mitGeloeschten,
                'supplier' => $mitGeloeschten,
                'fromStorageLocation.shelf.rack.warehouse',
                'toStorageLocation.shelf.rack.warehouse',
            ])
            ->when($validated['artikel_id'] ?? null, fn (Builder $query, int $id) => $query->where('article_id', $id))
            ->when($validated['lagerplatz_id'] ?? null, fn (Builder $query, int $id) => $query
                ->whereAny(['from_storage_location_id', 'to_storage_location_id'], $id))
            ->when($validated['art'] ?? null, fn (Builder $query, string $art) => $query->where('type', self::ARTEN[$art]))
            ->when($validated['von'] ?? null, fn (Builder $query, string $von) => $query
                ->where('created_at', '>=', CarbonImmutable::parse($von)->startOfDay()))
            ->when($validated['bis'] ?? null, fn (Builder $query, string $bis) => $query
                ->where('created_at', '<=', CarbonImmutable::parse($bis)->endOfDay()))
            ->latest()
            ->latest('id')
            ->paginate(perPage: $validated['pro_seite'] ?? 25, page: $validated['seite'] ?? 1);

        return Response::structured([
            'treffer_gesamt' => $bewegungen->total(),
            'seite' => $bewegungen->currentPage(),
            'seiten_gesamt' => $bewegungen->lastPage(),
            'bewegungen' => $bewegungen->getCollection()->map(fn (StockMovement $bewegung) => [
                'bewegung_id' => $bewegung->id,
                'zeitpunkt' => $bewegung->created_at->toIso8601String(),
                'art' => array_search($bewegung->type, self::ARTEN, true),
                'artikel_id' => $bewegung->article_id,
                'artikel' => $bewegung->article?->name,
                'menge' => $bewegung->quantity,
                'von_lagerplatz' => $this->lagerplatz($bewegung->from_storage_location_id, $bewegung->fromStorageLocation),
                'nach_lagerplatz' => $this->lagerplatz($bewegung->to_storage_location_id, $bewegung->toStorageLocation),
                'lieferant' => $bewegung->supplier?->name,
                'stueckpreis_eur' => $bewegung->unit_price === null ? null : (float) $bewegung->unit_price,
                'per_ki_gebucht' => $bewegung->mcp_client !== null,
            ])->all(),
        ]);
    }

    private function lagerplatz(?int $id, ?StorageLocation $lagerplatz): ?string
    {
        if ($id === null) {
            return null;
        }

        return $lagerplatz?->pfad() ?? 'Gelöschter Lagerplatz';
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'artikel_id' => $schema->integer()->description('Nur Bewegungen dieses Artikels.'),
            'lagerplatz_id' => $schema->integer()->description('Nur Bewegungen von oder zu diesem Lagerplatz.'),
            'art' => $schema->string()->enum(array_keys(self::ARTEN))->description('Nur Bewegungen dieser Art.'),
            'von' => $schema->string()->description('Erster Tag, Format JJJJ-MM-TT.'),
            'bis' => $schema->string()->description('Letzter Tag, Format JJJJ-MM-TT.'),
            'seite' => $schema->integer()->description('Seitenzahl, beginnt bei 1.')->min(1),
            'pro_seite' => $schema->integer()->description('Treffer je Seite, Standard 25.')->min(1)->max(100),
        ];
    }
}
