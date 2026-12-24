<?php

namespace Tests\Feature\Mcp;

use App\Enums\McpZugriff;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonInterval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\Passport;
use Tests\Concerns\NutztPassport;
use Tests\TestCase;

class McpAnmeldungTest extends TestCase
{
    use NutztPassport, RefreshDatabase;

    private const RUECKSPRUNG = 'https://claude.ai/api/mcp/auth_callback';

    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->passportSchluesselSetzen();
        $this->verifier = Str::random(64);
    }

    public function test_ohne_token_kommt_401_mit_verweis_auf_die_anmeldung(): void
    {
        // Ohne Accept-Header, damit Laravel nicht auf /login umleitet
        $antwort = $this->post('/mcp', [], ['Accept' => '*/*'])->assertUnauthorized();

        $this->assertStringContainsString(
            url('/.well-known/oauth-protected-resource/mcp'),
            $antwort->headers->get('WWW-Authenticate'),
        );
    }

    public function test_metadaten_beschreiben_server_und_pkce(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertJsonPath('resource', url('/mcp'));

        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('registration_endpoint', url('/oauth/register'))
            ->assertJsonPath('code_challenge_methods_supported', ['S256']);
    }

    public function test_nur_claude_und_chatgpt_duerfen_sich_registrieren(): void
    {
        foreach ([self::RUECKSPRUNG, 'https://chatgpt.com/connector_platform_oauth_redirect', 'https://chatgpt.com/connector/oauth/abc'] as $erlaubt) {
            $this->postJson('/oauth/register', ['client_name' => 'KI', 'redirect_uris' => [$erlaubt]])->assertCreated();
        }

        foreach (['https://boese.example/cb', 'https://claude.ai.boese.example/cb', 'http://claude.ai/cb', 'http://localhost:1234/cb'] as $verboten) {
            $this->postJson('/oauth/register', ['client_name' => 'KI', 'redirect_uris' => [$verboten]])->assertBadRequest();
        }
    }

    public function test_vollstaendiger_ablauf_von_der_registrierung_bis_zur_buchung(): void
    {
        $user = $this->benutzer(McpZugriff::Buchen);
        $stock = Stock::factory()->create(['quantity' => 1]);
        $token = $this->verbinden($user)->json('access_token');

        $werkzeuge = collect($this->mcp($token, 'tools/list')->assertOk()->json('result.tools'));
        $this->assertCount(9, $werkzeuge);
        $werkzeuge->each(function (array $werkzeug) {
            $this->assertNotEmpty($werkzeug['title'], $werkzeug['name']);
            $this->assertIsBool($werkzeug['annotations']['readOnlyHint'], $werkzeug['name']);
            $this->assertSame(! $werkzeug['annotations']['readOnlyHint'], $werkzeug['annotations']['destructiveHint'], $werkzeug['name']);
        });

        $this->mcp($token, 'tools/call', ['name' => 'bestand_buchen', 'arguments' => [
            'artikel_id' => $stock->article_id,
            'lagerplatz_id' => $stock->storage_location_id,
            'richtung' => 'zugang',
            'menge' => 2,
            'vorgangs_id' => (string) Str::uuid(),
        ]])->assertOk()->assertJsonPath('result.structuredContent.bestand_lagerplatz', 3);

        $this->assertSame('Claude', StockMovement::sole()->mcp_client);
        $this->assertSame($user->id, StockMovement::sole()->user_id);
    }

    public function test_mit_leserecht_fehlen_die_buchungswerkzeuge(): void
    {
        $token = $this->verbinden($this->benutzer(McpZugriff::Lesen))->json('access_token');

        $namen = collect($this->mcp($token, 'tools/list')->json('result.tools'))->pluck('name');

        $this->assertCount(7, $namen);
        $this->assertNotContains('bestand_buchen', $namen);
        $this->assertNotContains('bestand_korrigieren', $namen);
    }

    public function test_entzogener_zugang_wirkt_sofort(): void
    {
        $user = $this->benutzer(McpZugriff::Lesen);
        $token = $this->verbinden($user)->json('access_token');
        $this->mcp($token, 'tools/list')->assertOk();

        $this->artisan('mcp:zugriff', ['email' => $user->email, 'stufe' => 'none'])->assertSuccessful();

        $this->mcp($token, 'tools/list')->assertForbidden();
    }

    public function test_token_oeffnet_nur_den_mcp_server(): void
    {
        $token = $this->verbinden($this->benutzer(McpZugriff::Buchen))->json('access_token');
        $this->neueAnfrage();

        $this->withToken($token)->getJson('/api/user')->assertUnauthorized();
        $this->withToken($token)->getJson(route('articles.index'))->assertUnauthorized();
    }

    public function test_freigabeseite_nennt_ziel_und_rechte(): void
    {
        $this->actingAs($this->benutzer(McpZugriff::Lesen))
            ->get($this->freigabeAdresse($this->registrieren()))
            ->assertOk()
            ->assertSee('claude.ai')
            ->assertSee('Erlauben')
            ->assertDontSee('Korrekturen buchen');
    }

    public function test_ohne_ki_zugang_laesst_sich_nichts_erlauben(): void
    {
        $this->actingAs(User::factory()->create())
            ->get($this->freigabeAdresse($this->registrieren()))
            ->assertOk()
            ->assertSee('nicht freigeschaltet')
            ->assertDontSee('Erlauben');
    }

    public function test_nach_dem_login_laedt_der_browser_die_freigabeseite_vollstaendig(): void
    {
        $user = $this->benutzer(McpZugriff::Lesen);
        $adresse = $this->freigabeAdresse($this->registrieren());

        $this->get($adresse)->assertRedirect(route('login'));
        $weiter = $this->post('/login', ['email' => $user->email, 'password' => 'password'], ['X-Inertia' => 'true'])
            ->assertRedirect()
            ->headers->get('Location');
        $this->assertStringStartsWith(url('/oauth/authorize').'?', $weiter);

        $vollstaendig = $this->get($weiter, ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->headers->get('X-Inertia-Location');
        $this->get($vollstaendig)->assertOk()->assertSee('Erlauben');
    }

    public function test_verbindung_erscheint_im_profil_und_laesst_sich_trennen(): void
    {
        $user = $this->benutzer(McpZugriff::Lesen);
        $token = $this->verbinden($user);
        $clientId = $user->tokens()->sole()->client_id;

        $this->neueAnfrage();
        $this->actingAs($user)->get(route('profile.show'))->assertInertia(fn (AssertableInertia $seite) => $seite
            ->where('kiZugang.erlaubt', true)
            ->where('kiZugang.adresse', url('/mcp'))
            ->where('kiZugang.verbindungen.0.name', 'Claude'));

        $this->delete(route('mcp-verbindungen.destroy', $clientId))->assertRedirect();

        $this->neueAnfrage();
        $this->mcp($token->json('access_token'), 'tools/list')->assertUnauthorized();
        $this->erneuern($clientId, $token->json('refresh_token'))->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->actingAs($user)->get(route('profile.show'))
            ->assertInertia(fn (AssertableInertia $seite) => $seite->where('kiZugang.verbindungen', []));
    }

    public function test_verbindung_bleibt_nach_ablauf_des_zugriffstokens_sichtbar_und_erneuerbar(): void
    {
        // Das Token prüft seinen Ablauf mit der echten Uhr, travel() wirkt
        // dort nicht. Deshalb wird es gleich abgelaufen ausgestellt.
        Passport::tokensExpireIn(CarbonInterval::hours(-1));

        $user = $this->benutzer(McpZugriff::Lesen);
        $token = $this->verbinden($user);
        $clientId = $user->tokens()->sole()->client_id;

        $this->mcp($token->json('access_token'), 'tools/list')->assertUnauthorized();
        $this->neueAnfrage();
        $this->actingAs($user)->get(route('profile.show'))
            ->assertInertia(fn (AssertableInertia $seite) => $seite->has('kiZugang.verbindungen', 1));

        $this->neueAnfrage();
        $neu = $this->erneuern($clientId, $token->json('refresh_token'))->assertOk();
        $this->assertNotSame($token->json('refresh_token'), $neu->json('refresh_token'));

        // Jedes Erneuerungstoken gilt nur einmal
        $this->erneuern($clientId, $token->json('refresh_token'))->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    }

    public function test_fremde_verbindungen_lassen_sich_nicht_trennen(): void
    {
        $besitzer = $this->benutzer(McpZugriff::Lesen);
        $this->verbinden($besitzer);
        $token = $besitzer->tokens()->sole();

        $this->neueAnfrage();
        $this->actingAs(User::factory()->create())->delete(route('mcp-verbindungen.destroy', $token->client_id));

        $this->assertFalse($token->refresh()->revoked);
    }

    public function test_kommando_lehnt_unbekannte_angaben_ab(): void
    {
        $user = User::factory()->create();

        $this->artisan('mcp:zugriff', ['email' => 'niemand@example.org', 'stufe' => 'read'])->assertFailed();
        $this->artisan('mcp:zugriff', ['email' => $user->email, 'stufe' => 'alles'])->assertFailed();
        $this->artisan('mcp:zugriff')->expectsOutputToContain($user->email)->assertSuccessful();

        $this->assertSame(McpZugriff::Kein, $user->refresh()->mcp_access);
    }

    public function test_ki_zugang_laesst_sich_nicht_ueber_das_profil_setzen(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put('/user/profile-information', [
            'name' => 'Neu',
            'email' => $user->email,
            'mcp_access' => 'write',
        ]);

        $this->assertSame('Neu', $user->refresh()->name);
        $this->assertSame(McpZugriff::Kein, $user->mcp_access);
    }

    private function registrieren(): string
    {
        return $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => [self::RUECKSPRUNG],
        ])->assertCreated()->json('client_id');
    }

    private function freigabeAdresse(string $clientId): string
    {
        return url('/oauth/authorize').'?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => self::RUECKSPRUNG,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'zustand',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => url('/mcp'),
        ]);
    }

    /**
     * Durchläuft Registrierung, Freigabe und Codetausch wie Claude.
     */
    private function verbinden(User $user): TestResponse
    {
        $clientId = $this->registrieren();

        $this->actingAs($user)->get($this->freigabeAdresse($clientId))->assertOk();

        $ziel = $this->post('/oauth/authorize', ['auth_token' => session('authToken'), 'client_id' => $clientId])
            ->assertRedirect()
            ->headers->get('Location');
        $this->assertStringStartsWith(self::RUECKSPRUNG.'?', $ziel);
        parse_str(parse_url($ziel, PHP_URL_QUERY), $parameter);
        $this->assertSame('zustand', $parameter['state']);

        $this->neueAnfrage();

        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::RUECKSPRUNG,
            'code' => $parameter['code'],
            'code_verifier' => $this->verifier,
        ])->assertOk();
    }

    private function erneuern(string $clientId, string $refreshToken): TestResponse
    {
        return $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $refreshToken,
        ]);
    }

    /**
     * @param  array<string, mixed>  $parameter
     */
    private function mcp(string $token, string $methode, array $parameter = []): TestResponse
    {
        $this->neueAnfrage();

        return $this->withToken($token)->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $methode,
            'params' => (object) $parameter,
        ], ['Accept' => 'application/json, text/event-stream']);
    }

    /**
     * Vergisst Sitzung und angemeldeten Benutzer der vorigen Anfrage.
     */
    private function neueAnfrage(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->withoutToken();
    }
}
