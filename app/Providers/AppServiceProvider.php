<?php

namespace App\Providers;

use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Muss vor dem Registrieren der Passport-Routen feststehen. Die
        // Anmeldung per Gerätecode braucht hier niemand.
        Passport::$deviceCodeGrantEnabled = false;
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);

        $this->konfiguriereMcpZugang();
    }

    /**
     * Zugang für Claude und ChatGPT über OAuth.
     */
    private function konfiguriereMcpZugang(): void
    {
        Passport::authorizationView('mcp.authorize');

        // Claude und ChatGPT erneuern den Zugang selbst. Wer 60 Tage nichts
        // abfragt, muss sich neu anmelden.
        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(60));

        RateLimiter::for('mcp', fn (Request $request) => Limit::perMinute(60)->by($request->user()?->id ?? $request->ip()));
        RateLimiter::for('mcp-oauth', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
    }
}
