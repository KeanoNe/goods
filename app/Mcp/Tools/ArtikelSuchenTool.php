<?php

namespace App\Mcp\Tools;

use App\Models\Article;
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

#[Name('artikel_suchen')]
#[Title('Artikel suchen')]
#[Description('Sucht Artikel nach Name, Artikelnummer (SKU) oder Barcode und liefert Gesamtbestand und Mindestbestand. Ohne Suchbegriff werden alle Artikel aufgelistet. Mit nur_unterbestand erscheinen nur Artikel unter dem Mindestbestand.')]
#[IsReadOnly]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class ArtikelSuchenTool extends Tool
{
    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'suche' => ['nullable', 'string', 'max:100'],
            'nur_unterbestand' => ['nullable', 'boolean'],
            'seite' => ['nullable', 'integer', 'min:1'],
            'pro_seite' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $artikel = Article::query()
            ->withSum('stocks', 'quantity')
            ->tap(fn (Builder $query) => $this->filtereNachSuche($query, $validated['suche'] ?? ''))
            ->when($validated['nur_unterbestand'] ?? false, fn (Builder $query) => $query->whereRaw(
                '(select coalesce(sum(stocks.quantity), 0) from stocks where stocks.article_id = articles.id) < articles.minimum_stock'
            ))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(perPage: $validated['pro_seite'] ?? 25, page: $validated['seite'] ?? 1);

        return Response::structured([
            'treffer_gesamt' => $artikel->total(),
            'seite' => $artikel->currentPage(),
            'seiten_gesamt' => $artikel->lastPage(),
            'artikel' => $artikel->getCollection()->map(fn (Article $article) => [
                'artikel_id' => $article->id,
                'name' => $article->name,
                'sku' => $article->sku,
                'barcode' => $article->barcode,
                'bestand' => (int) $article->stocks_sum_quantity,
                'mindestbestand' => $article->minimum_stock,
                'unter_mindestbestand' => (int) $article->stocks_sum_quantity < $article->minimum_stock,
            ])->all(),
        ]);
    }

    /**
     * Jedes Wort muss in Name, SKU oder Barcode vorkommen.
     */
    private function filtereNachSuche(Builder $query, string $suche): void
    {
        foreach (preg_split('/\s+/', trim($suche), flags: PREG_SPLIT_NO_EMPTY) as $wort) {
            $query->whereAny(['name', 'sku', 'barcode'], 'like', '%'.addcslashes($wort, '%_\\').'%');
        }
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'suche' => $schema->string()->description('Suchbegriff. Mehrere Wörter müssen alle vorkommen.')->max(100),
            'nur_unterbestand' => $schema->boolean()->description('Nur Artikel, deren Bestand unter dem Mindestbestand liegt.'),
            'seite' => $schema->integer()->description('Seitenzahl, beginnt bei 1.')->min(1),
            'pro_seite' => $schema->integer()->description('Treffer je Seite, Standard 25.')->min(1)->max(100),
        ];
    }
}
