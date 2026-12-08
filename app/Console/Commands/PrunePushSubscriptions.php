<?php

namespace App\Console\Commands;

use App\Models\PushSubscription;
use App\Support\PushTokenCleaner;
use App\Traits\HandlesPushNotifications;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * T48: valida todos los tokens de push_subscriptions contra FCM y borra los que no sirven.
 *
 * Usa Messaging::validateRegistrationTokens(), que hace un envio en modo validate_only
 * (no llega nada al dispositivo) en lotes de hasta 500 tokens y separa:
 *  - unknown: FCM ya no conoce el token (NotRegistered / desinstalada / otro proyecto) -> se borra;
 *  - invalid: no es un token FCM valido -> se borra;
 *  - valid: se conserva.
 * Si un lote falla por red/cuota/credenciales, ese lote no se toca.
 * Con --dry-run solo informa.
 */
class PrunePushSubscriptions extends Command
{
    use HandlesPushNotifications;

    protected $signature = 'push:prune-subscriptions {--dry-run : Solo informar, no borrar}';

    protected $description = 'Valida los tokens push con FCM y borra las suscripciones caducadas o invalidas';

    private const BATCH = 500;

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $this->info($dryRun ? 'Modo --dry-run: no se borra nada.' : 'Se borraran las suscripciones con token caducado o invalido.');

        $messaging = $this->getFirebaseMessaging();
        $totals = ['checked' => 0, 'valid' => 0, 'unknown' => 0, 'invalid' => 0, 'deleted' => 0, 'failed_batches' => 0];

        PushSubscription::query()
            ->whereNotNull('device_token')
            ->where('device_token', '!=', '')
            ->orderBy('id')
            ->chunkById(self::BATCH, function ($subscriptions) use ($messaging, $dryRun, &$totals) {
                $tokens = $subscriptions->pluck('device_token')->unique()->values()->all();
                $totals['checked'] += count($tokens);

                try {
                    $result = $messaging->validateRegistrationTokens($tokens);
                } catch (\Throwable $e) {
                    $totals['failed_batches']++;
                    $this->error('Lote no validado ('.class_basename($e).'): '.$e->getMessage());
                    Log::warning('push:prune-subscriptions: lote no validado, no se borra nada de el', ['error' => $e->getMessage()]);

                    return;
                }

                $unknown = array_values($result['unknown'] ?? []);
                $invalid = array_values($result['invalid'] ?? []);
                $totals['valid'] += count($result['valid'] ?? []);
                $totals['unknown'] += count($unknown);
                $totals['invalid'] += count($invalid);

                if (! $dryRun) {
                    $totals['deleted'] += PushTokenCleaner::deleteTokens(array_merge($unknown, $invalid));
                }
            });

        $this->table(
            ['revisados', 'validos', 'no registrados', 'invalidos', 'borrados', 'lotes fallidos'],
            [[$totals['checked'], $totals['valid'], $totals['unknown'], $totals['invalid'], $totals['deleted'], $totals['failed_batches']]]
        );

        if ($dryRun) {
            $this->info('A borrar sin --dry-run: '.($totals['unknown'] + $totals['invalid']));
        }

        Log::info('push:prune-subscriptions', $totals + ['dry_run' => $dryRun]);

        return $totals['failed_batches'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
