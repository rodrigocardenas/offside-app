<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Telescope::night();

        $this->hideSensitiveRequestDetails();

        // Solo se registra todo en desarrollo real (ejecutando en local, no en el servidor
        // con APP_ENV=local por error): en produccion, solo errores, fallos y tareas.
        $isLocal = $this->app->environment('local') && ! $this->app->runningInConsole() && in_array(request()->getHost(), ['127.0.0.1', 'localhost'], true);

        Telescope::filter(function (IncomingEntry $entry) use ($isLocal) {
            return $isLocal ||
                   $entry->isReportableException() ||
                   $entry->isFailedRequest() ||
                   $entry->isFailedJob() ||
                   $entry->isScheduledTask() ||
                   $entry->hasMonitoredTag();
        });
    }

    /**
     * Prevent sensitive request details from being logged by Telescope.
     */
    protected function hideSensitiveRequestDetails(): void
    {
        // Siempre, en cualquier entorno: nunca guardar cookies de sesion, tokens ni contrasenas.
        Telescope::hideRequestParameters(['_token', 'password', 'password_confirmation', 'current_password']);

        Telescope::hideRequestHeaders([
            'cookie',
            'authorization',
            'x-csrf-token',
            'x-xsrf-token',
        ]);
    }

    /**
     * Exigir siempre el gate, tambien con APP_ENV=local: el paquete abre Telescope a
     * cualquiera en local, y produccion ha llegado a correr con APP_ENV=local.
     */
    protected function authorization(): void
    {
        $this->gate();

        Telescope::auth(fn ($request) => Gate::check('viewTelescope', [$request->user()]));
    }

    /**
     * Register the Telescope gate.
     *
     * This gate determines who can access Telescope in non-local environments.
     */
    protected function gate(): void
    {
        Gate::define('viewTelescope', function ($user) {
            // Permitir acceso si el usuario es admin o si es el usuario admin rodrigocardplaz_12
            return $user && ($user->is_admin || $user->hasRole('admin') || $user->email === 'rodrigocardplaz_12@offsideclub.com');
        });
    }
}
