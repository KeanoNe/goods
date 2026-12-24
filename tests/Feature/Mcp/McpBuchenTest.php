<?php

namespace Tests\Feature\Mcp;

use App\Enums\McpZugriff;
use App\Mcp\Servers\GoodsServer;
use App\Mcp\Tools\BestandBuchenTool;
use App\Mcp\Tools\BestandKorrigierenTool;
use App\Models\Article;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\Supplier;
use App\Models\User;
use App\Services\BestandsbuchungService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\NutztPassport;
use Tests\TestCase;

class McpBuchenTest extends TestCase
{
    use NutztPassport, RefreshDatabase;

    private User $user;

    private Stock $stock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->passportSchluesselSetzen();
        $this->user = $this->benutzer(McpZugriff::Buchen);
        $this->stock = Stock::factory()
            ->for(Article::factory()->state(['minimum_stock' => 5]))
            ->create(['quantity' => 10]);
    }

    public function test_zugang_schreibt_bestand_und_journal(): void
    {
        $supplier = Supplier::factory()->create();
        $this->stock->article->suppliers()->attach($supplier, ['price' => 3.2, 'is_default' => true]);

        $this->buchen(['richtung' => 'zugang', 'menge' => 5, 'lieferant_id' => $supplier->id, 'notiz' => 'Lieferung'])
            ->assertOk()
            ->assertStructuredContentPath('neu_gebucht', true)
            ->assertStructuredContentPath('bestand_lagerplatz', 15);

        $this->assertSame(15, $this->stock->refresh()->quantity);

        $bewegung = StockMovement::sole();
        $this->assertSame('in', $bewegung->type);
        $this->assertSame(5, $bewegung->quantity);
        $this->assertSame($this->stock->storage_location_id, $bewegung->to_storage_location_id);
        $this->assertNull($bewegung->from_storage_location_id);
        $this->assertSame($supplier->id, $bewegung->supplier_id);
        $this->assertEquals(3.2, $bewegung->unit_price);
        $this->assertSame($this->user->id, $bewegung->user_id);
        $this->assertSame('Lieferung', $bewegung->notes);
        $this->assertNotNull($bewegung->mcp_client);
    }

    public function test_abgang_meldet_unterschrittenen_mindestbestand(): void
    {
        $this->buchen(['richtung' => 'abgang', 'menge' => 6])
            ->assertOk()
            ->assertStructuredContentPath('bestand_gesamt', 4)
            ->assertStructuredContentPath('unter_mindestbestand', true);

        $this->assertSame('out', StockMovement::sole()->type);
    }

    public function test_abgang_ueber_den_bestand_wird_abgelehnt(): void
    {
        $this->buchen(['richtung' => 'abgang', 'menge' => 11])
            ->assertHasErrors(['Nicht genügend Bestand verfügbar. Aktueller Bestand: 10']);

        $this->assertNichtsGebucht();
    }

    public function test_dieselbe_vorgangs_id_bucht_nur_einmal(): void
    {
        $argumente = ['richtung' => 'abgang', 'menge' => 8, 'vorgangs_id' => (string) Str::uuid()];

        $this->buchen($argumente)->assertOk()->assertStructuredContentPath('neu_gebucht', true);

        // Der Rest würde für eine zweite Buchung nicht reichen. Die
        // Wiederholung muss trotzdem als bereits gebucht erkannt werden.
        $this->buchen([...$argumente, 'vorgangs_id' => strtoupper($argumente['vorgangs_id'])])
            ->assertOk()
            ->assertStructuredContentPath('neu_gebucht', false)
            ->assertStructuredContentPath('bestand_lagerplatz', 2);

        $this->assertSame(2, $this->stock->refresh()->quantity);
        $this->assertSame(1, StockMovement::count());
    }

    public function test_dieselbe_vorgangs_id_mit_anderer_menge_ist_ein_fehler(): void
    {
        $vorgangsId = (string) Str::uuid();
        $this->buchen(['richtung' => 'zugang', 'menge' => 1, 'vorgangs_id' => $vorgangsId])->assertOk();

        $this->buchen(['richtung' => 'zugang', 'menge' => 2, 'vorgangs_id' => $vorgangsId])
            ->assertHasErrors(['Es wurde nichts gebucht']);

        $this->assertSame(11, $this->stock->refresh()->quantity);
    }

    #[TestWith(['in', 3, 13])]
    #[TestWith(['out', 8, 2])]
    public function test_gleichzeitige_wiederholung_bucht_nur_einmal(string $typ, int $menge, int $erwarteterBestand): void
    {
        $vorgang = ['schluessel' => (string) Str::uuid(), 'client' => 'Claude'];
        $buchen = fn () => app(BestandsbuchungService::class)
            ->buchen($this->user, $this->stock->article, $this->stock->storageLocation, $typ, $menge, vorgang: $vorgang);

        // Die zweite Buchung läuft vollständig durch, nachdem die erste
        // geprüft hat, ob es den Vorgang schon gibt.
        $dazwischen = null;
        DB::listen(function (QueryExecuted $abfrage) use (&$dazwischen, $buchen) {
            if ($dazwischen === null && str_contains($abfrage->sql, 'idempotency_key')) {
                $dazwischen = false;
                $dazwischen = $buchen();
            }
        });

        $ergebnis = $buchen();

        $this->assertFalse($dazwischen['wiederholt']);
        $this->assertTrue($ergebnis['wiederholt']);
        $this->assertTrue($ergebnis['movement']->is($dazwischen['movement']));
        $this->assertSame($erwarteterBestand, $this->stock->refresh()->quantity);
        $this->assertSame(1, StockMovement::count());
    }

    public function test_nicht_zugeordneter_lagerplatz_wird_abgelehnt(): void
    {
        $this->buchen(['richtung' => 'zugang', 'menge' => 1, 'lagerplatz_id' => StorageLocation::factory()->create()->id])
            ->assertHasErrors(['nicht zugeordnet']);

        $this->assertNichtsGebucht();
        $this->assertSame(1, Stock::count());
    }

    public function test_geloeschter_lagerplatz_und_artikel_werden_abgelehnt(): void
    {
        $this->stock->storageLocation->delete();
        $this->buchen(['richtung' => 'zugang', 'menge' => 1])->assertHasErrors();

        $this->stock->storageLocation()->withTrashed()->first()->restore();
        $this->stock->article->delete();
        $this->buchen(['richtung' => 'zugang', 'menge' => 1])->assertHasErrors(['Diesen Artikel gibt es nicht']);

        $this->assertNichtsGebucht();
    }

    public function test_fremder_lieferant_wird_abgelehnt(): void
    {
        $this->buchen(['richtung' => 'zugang', 'menge' => 1, 'lieferant_id' => Supplier::factory()->create()->id])
            ->assertHasErrors(['nicht zugeordnet']);

        $this->assertNichtsGebucht();
    }

    public function test_ungueltige_mengen_und_fehlende_vorgangs_id_werden_abgelehnt(): void
    {
        $this->buchen(['richtung' => 'zugang', 'menge' => 0])->assertHasErrors();
        $this->buchen(['richtung' => 'zugang', 'menge' => -5])->assertHasErrors();
        $this->buchen(['richtung' => 'zugang', 'menge' => 1, 'vorgangs_id' => null])->assertHasErrors();
        $this->buchen(['richtung' => 'zugang', 'menge' => 1, 'vorgangs_id' => 'abc'])->assertHasErrors();

        $this->assertNichtsGebucht();
    }

    public function test_korrektur_bucht_die_differenz(): void
    {
        $this->korrigieren(['erwarteter_bestand' => 10, 'neuer_bestand' => 7])
            ->assertOk()
            ->assertStructuredContentPath('bestand_lagerplatz', 7);

        $bewegung = StockMovement::sole();
        $this->assertSame('correction', $bewegung->type);
        $this->assertSame(3, $bewegung->quantity);
        $this->assertSame($this->stock->storage_location_id, $bewegung->from_storage_location_id);
        $this->assertNull($bewegung->to_storage_location_id);
        $this->assertSame('Bestandskorrektur', $bewegung->notes);
    }

    public function test_korrektur_auf_veralteter_grundlage_wird_abgelehnt(): void
    {
        $this->korrigieren(['erwarteter_bestand' => 9, 'neuer_bestand' => 7])
            ->assertHasErrors(['Der Bestand hat sich geändert. Aktueller Bestand: 10']);

        $this->assertNichtsGebucht();
    }

    public function test_wiederholte_korrektur_ueberschreibt_spaetere_buchungen_nicht(): void
    {
        $argumente = ['erwarteter_bestand' => 10, 'neuer_bestand' => 7, 'vorgangs_id' => (string) Str::uuid()];
        $this->korrigieren($argumente)->assertOk();
        $this->buchen(['richtung' => 'zugang', 'menge' => 3])->assertOk();

        $this->korrigieren($argumente)
            ->assertOk()
            ->assertStructuredContentPath('neu_gebucht', false)
            ->assertStructuredContentPath('bestand_lagerplatz', 10);

        $this->assertSame(2, StockMovement::count());
    }

    public function test_korrektur_ohne_abweichung_schreibt_keine_bewegung(): void
    {
        $this->korrigieren(['erwarteter_bestand' => 10, 'neuer_bestand' => 10])
            ->assertOk()
            ->assertStructuredContentPath('neu_gebucht', false);

        $this->assertNichtsGebucht();
    }

    public function test_mit_leserecht_lassen_sich_buchungswerkzeuge_nicht_aufrufen(): void
    {
        $this->user->forceFill(['mcp_access' => McpZugriff::Lesen])->save();

        $this->buchen(['richtung' => 'zugang', 'menge' => 1])->assertNotRegistered();
        $this->korrigieren(['erwarteter_bestand' => 10, 'neuer_bestand' => 1])->assertNotRegistered();

        $this->assertNichtsGebucht();
    }

    /**
     * @param  array<string, mixed>  $argumente
     */
    private function buchen(array $argumente): TestResponse
    {
        return $this->tool(BestandBuchenTool::class, $argumente);
    }

    /**
     * @param  array<string, mixed>  $argumente
     */
    private function korrigieren(array $argumente): TestResponse
    {
        return $this->tool(BestandKorrigierenTool::class, $argumente);
    }

    /**
     * @param  class-string  $tool
     * @param  array<string, mixed>  $argumente
     */
    private function tool(string $tool, array $argumente): TestResponse
    {
        return GoodsServer::actingAs($this->user, 'api')->tool($tool, [
            'artikel_id' => $this->stock->article_id,
            'lagerplatz_id' => $this->stock->storage_location_id,
            'vorgangs_id' => (string) Str::uuid(),
            ...$argumente,
        ]);
    }

    private function assertNichtsGebucht(): void
    {
        $this->assertSame(10, $this->stock->refresh()->quantity);
        $this->assertSame(0, StockMovement::count());
    }
}
