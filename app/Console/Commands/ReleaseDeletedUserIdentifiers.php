<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * T56: libera email/google_id/google_email de las cuentas borradas (soft delete) antes de
 * que el borrado lo hiciera solo, para que esas personas puedan volver a registrarse.
 * Idempotente. Dry-run por defecto.
 */
class ReleaseDeletedUserIdentifiers extends Command
{
    protected $signature = 'users:release-deleted-identifiers {--apply : Aplica los cambios (por defecto solo cuenta)}';

    protected $description = 'Libera email y Google de las cuentas borradas (dry-run por defecto)';

    public function handle(): int
    {
        $pending = User::onlyTrashed()
            ->where(fn ($query) => $query
                ->where('email', 'not like', '%@'.User::DELETED_EMAIL_DOMAIN)
                ->orWhereNull('email')
                ->orWhereNotNull('google_id')
                ->orWhereNotNull('google_email'));

        $count = (clone $pending)->count();

        if (! $this->option('apply')) {
            $this->info("Dry-run: {$count} cuenta(s) borrada(s) con identificadores por liberar. Usa --apply para liberarlos.");

            return self::SUCCESS;
        }

        $released = 0;
        $pending->chunkById(200, function ($users) use (&$released) {
            foreach ($users as $user) {
                if ($user->releaseIdentifiers()) {
                    $released++;
                }
            }
        });

        $this->info("Liberados los identificadores de {$released} cuenta(s) borrada(s).");

        return self::SUCCESS;
    }
}
