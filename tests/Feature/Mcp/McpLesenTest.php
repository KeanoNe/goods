<?php

namespace Tests\Feature\Mcp;

use App\Enums\McpZugriff;
use App\Mcp\Servers\GoodsServer;
use App\Mcp\Tools\ArtikelAnzeigenTool;
use App\Mcp\Tools\ArtikelSuchenTool;
use App\Mcp\Tools\BestandswertAbrufenTool;
use App\Mcp\Tools\BewegungenAuflistenTool;
use App\Mcp\Tools\BilanzAbrufenTool;
use App\Mcp\Tools\LagerplaetzeSuchenTool;
use App\Mcp\Tools\LagerplatzAnzeigenTool;
use App\Models\Article;
use App\Models\Rack;
use App\Models\Shelf;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Server\Testing\TestResponse;
use Tests\Concerns\NutztPassport;
use Tests\TestCase;

class McpLesenTest extends TestCase
{
    use NutztPassport, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->passportSchluesselSetzen();
        $this->user = $this->benutzer(McpZugriff::Lesen);
    }

    public function test_artikel_werden_nach_name_sku_und_barcode_gefunden(): void
    {
        $schraube = Article::factory()->create(['name' => 'Schraube M8 verzinkt', 'sku' => 'SR-1', 'barcode' => '4001']);
        Article::factory()->create(['name' => 'Mutter M8', 'sku' => 'MU-1', 'barcode' => '4002']);

        foreach (['schraube verzinkt', 'verzinkt M8', 'SR-1', '4001'] as $suche) {
            $this->tool(ArtikelSuchenTool::class, ['suche' => $suche])
                ->assertOk()
                ->assertStructuredContentPath('treffer_gesamt', 1)
                ->assertStructuredContentPath('artikel.0.artikel_id', $schraube->id);
        }
    }

    public function test_platzhalterzeichen_im_suchbegriff_finden_nicht_alles(): void
    {
        Article::factory()->create(['name' => 'Schraube', 'sku' => 'A1', 'barcode' => '1']);

        $this->tool(ArtikelSuchenTool::class, ['suche' => '%'])
            ->assertOk()
            ->assertStructuredContentPath('treffer_gesamt', 0);
    }

    public function test_unterbestand_beruecksichtigt_alle_lagerplaetze_und_artikel_ohne_bestand(): void
    {
        $zuWenig = Article::factory()->create(['name' => 'A', 'minimum_stock' => 10]);
        Stock::factory()->for($zuWenig)->count(2)->create(['quantity' => 4]);
        $genau = Article::factory()->create(['name' => 'B', 'minimum_stock' => 10]);
        Stock::factory()->for($genau)->count(2)->create(['quantity' => 5]);
        $ohne = Article::factory()->create(['name' => 'C', 'minimum_stock' => 1]);

        $this->tool(ArtikelSuchenTool::class, ['nur_unterbestand' => true])
            ->assertOk()
            ->assertStructuredContentPath('treffer_gesamt', 2)
            ->assertStructuredContentPath('artikel.0.artikel_id', $zuWenig->id)
            ->assertStructuredContentPath('artikel.0.bestand', 8)
            ->assertStructuredContentPath('artikel.1.artikel_id', $ohne->id)
            ->assertStructuredContentPath('artikel.1.bestand', 0);
    }

    public function test_artikel_werden_seitenweise_geliefert(): void
    {
        Article::factory()->count(3)->create();

        $this->tool(ArtikelSuchenTool::class, ['pro_seite' => 2, 'seite' => 2])
            ->assertOk()
            ->assertStructuredContentPath('seiten_gesamt', 2)
            ->assertStructuredContentCount(1, 'artikel');
    }

    public function test_geloeschte_artikel_erscheinen_nicht(): void
    {
        $article = Article::factory()->create();
        $article->delete();

        $this->tool(ArtikelSuchenTool::class)->assertStructuredContentPath('treffer_gesamt', 0);
        $this->tool(ArtikelAnzeigenTool::class, ['artikel_id' => $article->id])->assertHasErrors(['Diesen Artikel gibt es nicht']);
    }

    public function test_artikel_zeigt_lagerplaetze_und_lieferanten_ohne_kontaktdaten(): void
    {
        $article = Article::factory()->create(['minimum_stock' => 5]);
        $platz = $this->lagerplatz();
        Stock::factory()->for($article)->for($platz)->create(['quantity' => 7]);
        $supplier = Supplier::factory()->create(['name' => 'Muster GmbH', 'email' => 'einkauf@muster.example']);
        $article->suppliers()->attach($supplier, ['price' => 1.5, 'is_default' => true]);

        $this->tool(ArtikelAnzeigenTool::class, ['artikel_id' => $article->id])
            ->assertOk()
            ->assertStructuredContentPath('bestand', 7)
            ->assertStructuredContentPath('unter_mindestbestand', false)
            ->assertStructuredContentPath('lagerplaetze.0.lagerplatz', 'Halle 2 - Regal A - Fach 1 - Platz 9')
            ->assertStructuredContentPath('lieferanten.0.stueckpreis_eur', 1.5)
            ->assertStructuredContentPath('lieferanten.0.standard', true)
            ->assertDontSee('einkauf@muster.example');
    }

    public function test_lagerplaetze_werden_ueber_alle_ebenen_gefunden(): void
    {
        $platz = $this->lagerplatz();
        StorageLocation::factory()->create(['name' => 'Anderer']);

        $this->tool(LagerplaetzeSuchenTool::class, ['suche' => 'Halle 2 Regal A'])
            ->assertOk()
            ->assertStructuredContentPath('treffer_gesamt', 1)
            ->assertStructuredContentPath('lagerplaetze.0.lagerplatz_id', $platz->id);
    }

    public function test_lagerplatz_zeigt_nur_nicht_geloeschte_artikel(): void
    {
        $platz = $this->lagerplatz();
        $sichtbar = Stock::factory()->for($platz)->create(['quantity' => 3]);
        Stock::factory()->for($platz)->create()->article->delete();

        $this->tool(LagerplatzAnzeigenTool::class, ['lagerplatz_id' => $platz->id])
            ->assertOk()
            ->assertStructuredContentCount(1, 'artikel')
            ->assertStructuredContentPath('artikel.0.artikel_id', $sichtbar->article_id)
            ->assertStructuredContentPath('artikel.0.menge', 3);
    }

    public function test_bewegungen_nennen_weder_mitarbeiter_noch_notiz(): void
    {
        $platz = $this->lagerplatz();
        StockMovement::factory()->create([
            'type' => 'in',
            'from_storage_location_id' => null,
            'to_storage_location_id' => $platz->id,
            'user_id' => User::factory()->create(['name' => 'Erika Beispiel'])->id,
            'notes' => 'Geliefert an Erika Beispiel',
            'quantity' => 6,
        ]);

        $this->tool(BewegungenAuflistenTool::class, ['art' => 'zugang', 'lagerplatz_id' => $platz->id])
            ->assertOk()
            ->assertStructuredContentPath('treffer_gesamt', 1)
            ->assertStructuredContentPath('bewegungen.0.art', 'zugang')
            ->assertStructuredContentPath('bewegungen.0.menge', 6)
            ->assertStructuredContentPath('bewegungen.0.per_ki_gebucht', false)
            ->assertDontSee('Erika');
    }

    public function test_bewegungen_lassen_sich_nach_zeitraum_filtern(): void
    {
        $article = Article::factory()->create();
        foreach (['2026-01-31 23:59:59', '2026-02-01 00:00:00', '2026-02-28 23:59:59', '2026-03-01 00:00:00'] as $zeitpunkt) {
            StockMovement::factory()->for($article)->create(['created_at' => $zeitpunkt]);
        }

        $this->tool(BewegungenAuflistenTool::class, ['artikel_id' => $article->id, 'von' => '2026-02-01', 'bis' => '2026-02-28'])
            ->assertOk()
            ->assertStructuredContentPath('treffer_gesamt', 2);
    }

    public function test_bilanz_und_bestandswert_rechnen_wie_die_bilanzseite(): void
    {
        $article = Article::factory()->create();
        $platz = $this->lagerplatz();
        Stock::factory()->for($article)->for($platz)->create(['quantity' => 4]);
        StockMovement::factory()->for($article)->create([
            'type' => 'in',
            'from_storage_location_id' => null,
            'to_storage_location_id' => $platz->id,
            'supplier_id' => Supplier::factory()->create()->id,
            'quantity' => 4,
            'unit_price' => 2.5,
            'created_at' => '2026-02-10 10:00:00',
        ]);

        $this->tool(BilanzAbrufenTool::class, ['von' => '2026-02-01', 'bis' => '2026-02-28'])
            ->assertOk()
            ->assertStructuredContentPath('gesamtsumme_eur', fn ($wert) => (float) $wert === 10.0);

        $this->tool(BestandswertAbrufenTool::class)
            ->assertOk()
            ->assertStructuredContentPath('gesamtwert_eur', fn ($wert) => (float) $wert === 10.0)
            ->assertStructuredContentPath('artikel.0.menge', 4);
    }

    public function test_bestandswert_liefert_seiten_aber_immer_den_gesamtwert(): void
    {
        foreach ([1.0, 3.0, 2.0] as $preis) {
            $article = Article::factory()->create(['name' => "Preis {$preis}"]);
            $article->suppliers()->attach(Supplier::factory()->create(), ['price' => $preis, 'is_default' => true]);
            Stock::factory()->for($article)->create(['quantity' => 1]);
        }

        $this->tool(BestandswertAbrufenTool::class, ['pro_seite' => 2])
            ->assertOk()
            ->assertStructuredContentPath('gesamtwert_eur', fn ($wert) => (float) $wert === 6.0)
            ->assertStructuredContentPath('seiten_gesamt', 2)
            ->assertStructuredContentCount(2, 'artikel')
            ->assertStructuredContentPath('artikel.0.wert_eur', fn ($wert) => (float) $wert === 3.0);

        $this->tool(BestandswertAbrufenTool::class, ['pro_seite' => 2, 'seite' => 2])
            ->assertStructuredContentPath('artikel.0.wert_eur', fn ($wert) => (float) $wert === 1.0);
    }

    public function test_bilanz_lehnt_verdrehten_zeitraum_ab(): void
    {
        $this->tool(BilanzAbrufenTool::class, ['von' => '2026-03-01', 'bis' => '2026-02-01'])->assertHasErrors();
    }

    /**
     * @param  class-string  $tool
     * @param  array<string, mixed>  $argumente
     */
    private function tool(string $tool, array $argumente = []): TestResponse
    {
        return GoodsServer::actingAs($this->user, 'api')->tool($tool, $argumente);
    }

    private function lagerplatz(): StorageLocation
    {
        $halle = Warehouse::factory()->create(['name' => 'Halle 2']);
        $regal = Rack::factory()->for($halle)->create(['name' => 'Regal A']);
        $fach = Shelf::factory()->for($regal)->create(['name' => 'Fach 1']);

        return StorageLocation::factory()->for($fach)->create(['name' => 'Platz 9']);
    }
}
