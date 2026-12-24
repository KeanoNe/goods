<?php

namespace App\Mcp\Tools;

use App\Services\BestandswertService;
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

#[Name('bestandswert_abrufen')]
#[Title('Bestandswert abrufen')]
#[Description('Liefert den aktuellen Wert des gesamten Lagers in Euro je Artikel (FIFO), wertvollste Artikel zuerst. Mengen ohne hinterlegten Preis sind nicht im Wert enthalten und werden als ohne_preis ausgewiesen. Das beim Antworten immer mit angeben.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class BestandswertAbrufenTool extends Tool
{
    public function handle(Request $request, BestandswertService $bestandswert): ResponseFactory
    {
        $validated = $request->validate([
            'seite' => ['nullable', 'integer', 'min:1'],
            'pro_seite' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $bericht = $bestandswert->build();
        $artikel = collect($bericht['articles'])->sortByDesc('subtotal');
        $proSeite = $validated['pro_seite'] ?? 50;
        $seite = $validated['seite'] ?? 1;

        return Response::structured([
            'stichtag' => $bericht['stichtag']->toIso8601String(),
            'gesamtwert_eur' => $bericht['grand_total'],
            'artikel_gesamt' => $bericht['artikel_gesamt'],
            'ohne_preis' => [
                'artikel' => $bericht['ohne_preis_artikel'],
                'menge' => $bericht['ohne_preis_menge'],
            ],
            'seite' => $seite,
            'seiten_gesamt' => max(1, (int) ceil($artikel->count() / $proSeite)),
            'artikel' => $artikel->forPage($seite, $proSeite)->values()->map(fn (array $artikel) => [
                'artikel_id' => $artikel['article_id'],
                'sku' => $artikel['sku'],
                'name' => $artikel['name'],
                'geloescht' => $artikel['geloescht'],
                'menge' => array_sum(array_column($artikel['rows'], 'quantity')),
                'wert_eur' => $artikel['subtotal'],
            ])->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'seite' => $schema->integer()->description('Seitenzahl der Artikelliste, beginnt bei 1.')->min(1),
            'pro_seite' => $schema->integer()->description('Artikel je Seite, Standard 50.')->min(1)->max(100),
        ];
    }
}
