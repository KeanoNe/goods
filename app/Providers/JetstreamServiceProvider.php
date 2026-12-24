<?php

namespace App\Providers;

use App\Actions\Jetstream\DeleteUser;
use App\Services\McpVerbindungService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Laravel\Jetstream\Jetstream;

class JetstreamServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configurePermissions();

        Jetstream::deleteUsersUsing(DeleteUser::class);

        Jetstream::inertia()->whenRendering('Profile/Show', fn (Request $request, array $data) => [
            ...$data,
            'kiZugang' => [
                'erlaubt' => $request->user()->mcp_access->darfLesen(),
                'bezeichnung' => $request->user()->mcp_access->bezeichnung(),
                'adresse' => route('mcp'),
                'verbindungen' => app(McpVerbindungService::class)->aktive($request->user()),
            ],
        ]);

        Vite::prefetch(concurrency: 3);
    }

    /**
     * Configure the permissions that are available within the application.
     */
    protected function configurePermissions(): void
    {
        Jetstream::defaultApiTokenPermissions(['read']);

        Jetstream::permissions([
            'create',
            'read',
            'update',
            'delete',
        ]);
    }
}
