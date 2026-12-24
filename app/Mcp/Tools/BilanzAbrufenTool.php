<?php

namespace App\Mcp\Tools;

use App\Services\BalanceReportService;
use Carbon\CarbonImmutable;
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

#[Name('bilanz_abrufen')]
#[Title('Bestandsbilanz abrufen')]
#[Description('Liefert die Bestandsbilanz eines Zeitraums: Zugänge minus Abgänge je Artikel, Lieferant und Stückpreis mit Zwischensummen und Gesamtsumme in Euro. Korrekturen und Umlagerungen zählen nicht mit.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class BilanzAbrufenTool extends Tool
{
    public function handle(Request $request, BalanceReportService $bilanz): ResponseFactory
    {
        $validated = $request->validate([
            'von' => ['required', 'date_format:Y-m-d'],
            'bis' => ['required', 'date_format:Y-m-d', 'after_or_equal:von'],
            'seite' => ['nullable', 'integer', 'min:1'],
            'pro_seite' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $bericht = $bilanz->build(CarbonImmutable::parse($validated['von']), CarbonImmutable::parse($validated['bis']));

        $artikel = collect($bericht['articles']);
        $proSeite = $validated['pro_seite'] ?? 50;
        $seite = $validated['seite'] ?? 1;

        return Response::structured([
            'von' => $validated['von'],
            'bis' => $validated['bis'],
            'gesamtsumme_eur' => $bericht['grand_total'],
            'seite' => $seite,
            'seiten_gesamt' => max(1, (int) ceil($artikel->count() / $proSeite)),
            'artikel' => $artikel->forPage($seite, $proSeite)->values()->map(fn (array $artikel) => [
                'artikel_id' => $artikel['article_id'],
                'sku' => $artikel['sku'],
                'name' => $artikel['name'],
                'zwischensumme_eur' => $artikel['subtotal'],
                'zeilen' => array_map(fn (array $zeile) => [
                    'lieferant' => $zeile['supplier'],
                    'menge' => $zeile['quantity'],
                    'stueckpreis_eur' => $zeile['unit_price'],
                    'wert_eur' => $zeile['total'],
                ], $artikel['rows']),
            ])->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'von' => $schema->string()->description('Erster Tag, Format JJJJ-MM-TT.')->required(),
            'bis' => $schema->string()->description('Letzter Tag, Format JJJJ-MM-TT.')->required(),
            'seite' => $schema->integer()->description('Seitenzahl der Artikelliste, beginnt bei 1.')->min(1),
            'pro_seite' => $schema->integer()->description('Artikel je Seite, Standard 50.')->min(1)->max(100),
        ];
    }
}
