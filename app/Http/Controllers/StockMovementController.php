<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Rules\ZugeordneterLieferant;
use App\Services\BestandsbuchungService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class StockMovementController extends Controller
{
    public function __construct(
        private readonly BestandsbuchungService $buchungen,
    ) {}

    public function index()
    {
        // Lade die letzten Bewegungen für die Übersicht
        $movements = StockMovement::with(['article', 'fromStorageLocation', 'toStorageLocation', 'user'])
            ->latest()
            ->paginate(15);

        return Inertia::render('StockMovement/Index', [
            'movements' => $movements,
        ]);
    }

    public function getLocation(StorageLocation $storageLocation)
    {
        $location = StorageLocation::with([
            'shelf.rack.warehouse',
            'stocks' => function ($query) {
                // Nur Stocks laden, deren verknüpfte Article nicht gelöscht sind
                $query->whereHas('article', function ($query) {
                    $query->whereNull('deleted_at');
                });
            },
            'stocks.article',
            'stocks.article.suppliers',
        ])->findOrFail($storageLocation->id);

        $stocks = $location->stocks->map(function ($stock) {
            $suppliers = $stock->article->suppliers;
            $standard = $suppliers->first(fn ($supplier) => (bool) $supplier->pivot->is_default);

            return [
                'id' => $stock->article->id,
                'name' => $stock->article->name,
                'current_stock' => $stock->quantity,
                'sku' => $stock->article->sku,
                'suppliers' => $suppliers->map(fn ($supplier) => [
                    'id' => $supplier->id,
                    'name' => $supplier->name,
                    'price' => $supplier->pivot->price,
                ])->values(),
                'default_supplier_id' => $standard?->id,
            ];
        });

        return response()->json([
            'location' => [
                'id' => $location->id,
                'name' => sprintf(
                    '%s - %s - %s - %s',
                    $location->shelf->rack->warehouse->name,
                    $location->shelf->rack->name,
                    $location->shelf->name,
                    $location->name
                ),
                'stocks' => $stocks,
            ],
        ]);
    }

    public function update(Request $request)
    {
        try {
            $validated = $request->validate([
                'location_id' => 'required|exists:storage_locations,id',
                'quantity' => 'required|integer|min:1',
                'type' => 'required|in:add,remove',
                'article_id' => 'required|exists:articles,id',
                'supplier_id' => ['nullable', new ZugeordneterLieferant($request->input('article_id'))],
                'notes' => 'nullable|string|max:1000',
            ]);

            $article = Article::findOrFail($validated['article_id']);

            $ergebnis = $this->buchungen->buchen(
                user: $request->user(),
                article: $article,
                storageLocation: StorageLocation::findOrFail($validated['location_id']),
                typ: $validated['type'] === 'add' ? 'in' : 'out',
                menge: (int) $validated['quantity'],
                supplierId: empty($validated['supplier_id']) ? null : (int) $validated['supplier_id'],
                notiz: $validated['notes'] ?? null,
            );

            // Prüfe Mindestbestand und bereite Warnung vor
            $warning = null;
            if ($ergebnis['bestand'] <= $article->minimum_stock) {
                $warning = "Achtung: Bestand unterschreitet Mindestbestand von {$article->minimum_stock}!";
            }

            return response()->json([
                'message' => 'Bestand erfolgreich aktualisiert',
                'current_stock' => $ergebnis['bestand'],
                'movement' => $ergebnis['movement']->load(['article', 'fromStorageLocation', 'toStorageLocation', 'user']),
                'warning' => $warning,
            ]);

        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Ein Fehler ist aufgetreten: '.$e->getMessage(),
            ], 500);
        }
    }
}
