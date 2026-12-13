<?php

namespace App\Console;

use App\Jobs\SendDailyPointsEarnedPushNotification;
use App\Jobs\SendDailyUnanswerQuestionReminderPushNotification;
use App\Jobs\SendRankingOvertakenPushNotification;
use App\Jobs\UpdateFinishedMatchesJob;
use App\Jobs\UpdateGroupTotalPointsJob;
use App\Jobs\VerifyFinishedMatchesHourlyJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Log;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Obtener fixtures de múltiples ligas cada noche a las 23:00 UTC
        $schedule->command('app:update-fixtures-nightly')
            ->dailyAt('23:00')
            ->timezone('UTC')
            ->name('update-fixtures-nightly')
            ->onFailure(function () {
                Log::error('Error en la actualización nocturna de fixtures');
            })
            // T44: recalcular destacados justo despues de importar (y promover sus preguntas abiertas)
            ->then(function () {
                \Illuminate\Support\Facades\Artisan::call('matches:update-featured');
            });

        // PIPELINE DIARIO:
        // 1️⃣ Cada hora: Actualizar status de partidos terminados (API Football + Gemini)
        $schedule->job(new UpdateFinishedMatchesJob)
            ->hourly()
            ->name('update-finished-matches')
            ->withoutOverlapping(10)
            ->timezone('UTC')
            ->onSuccess(function () {
                Log::info('✅ update-finished-matches completado: partidos actualizados desde API y Gemini');
            })
            ->onFailure(function ($exception) {
                Log::error('❌ update-finished-matches falló', [
                    'error' => $exception->getMessage(),
                ]);
            });

        // 2️⃣ Cada hora (15 minutos después): Verificar respuestas de partidos ya terminados
        // Este job DEPENDE de que UpdateFinishedMatchesJob haya marcado los partidos como FINISHED
        // BUG #7 FIX: Aumentar timing gap de :05 a :15 para dar más tiempo a ProcessMatchBatchJob
        $schedule->job(new VerifyFinishedMatchesHourlyJob)
            ->hourlyAt(15)
            ->timezone('UTC')
            ->name('verify-matches-hourly')
            ->withoutOverlapping(15)
            ->onSuccess(function () {
                Log::info('✅ verify-matches-hourly completado correctamente');
            })
            ->onFailure(function ($exception) {
                Log::error('❌ verify-matches-hourly falló', [
                    'error' => $exception->getMessage(),
                ]);
            });

        // 3️⃣ Cada hora (:20): Health check del ciclo de verificación (BUG #7 FIX)
        // Monitorea que el flujo de resultados → verificación → puntos está funcionando
        $schedule->job(new \App\Jobs\VerifyBatchHealthCheckJob)
            ->hourly()
            ->timezone('UTC')
            ->at(':20')  // 20 minutos después de la hora
            ->name('verify-batch-health-check')
            ->withoutOverlapping(10);

        // 3️⃣.5️⃣ Cada hora (:30): Actualizar caché de total_points en grupos
        // Calcula la suma de puntos de todos los usuarios en cada grupo
        // Phase 1: Group Summary feature
        // C14: cada minuto, push a quien pidio recordatorio de un directo de Comunidad que empieza en <= 5 min
        $schedule->job(new \App\Jobs\SendCommunityLiveRemindersJob)
            ->everyMinute()
            ->name('community-live-reminders')
            ->onOneServer()
            ->withoutOverlapping(5);

        $schedule->job(new UpdateGroupTotalPointsJob)
            ->hourly()
            ->name('update-group-total-points')
            ->timezone('UTC')
            ->at(':30')  // 30 minutos después de la hora
            ->onOneServer() // Solo ejecutar en un servidor si hay múltiples
            ->withoutOverlapping(10)
            ->onSuccess(function () {
                Log::info('✅ UpdateGroupTotalPointsJob ran successfully');
            })
            ->onFailure(function ($exception) {
                Log::error('❌ UpdateGroupTotalPointsJob failed', [
                    'error' => $exception->getMessage(),
                ]);
            });

        // 4️⃣ Diaria (18:00 UTC): Enviar reminder de preguntas sin responder
        // Notifica a usuarios si tienen preguntas predictivas pendientes de responder
        $schedule->job(new SendDailyUnanswerQuestionReminderPushNotification)
            ->dailyAt('18:00')
            ->timezone('UTC')
            ->name('daily-unanswer-questions-reminder')
            ->withoutOverlapping(10)
            ->onSuccess(function () {
                Log::info('✅ daily-unanswer-questions-reminder completado: reminders enviados');
            })
            ->onFailure(function ($exception) {
                Log::error('❌ daily-unanswer-questions-reminder falló', [
                    'error' => $exception->getMessage(),
                ]);
            });

        // 5️⃣ Diaria (19:00 UTC): Notificar puntos ganados en el día
        $schedule->job(new SendDailyPointsEarnedPushNotification)
            ->dailyAt('19:00')
            ->timezone('UTC')
            ->name('daily-points-earned')
            ->withoutOverlapping(10);

        // 6️⃣ Diaria (20:00 UTC): Notificar cuando el usuario ha sido superado en el ranking
        $schedule->job(new SendRankingOvertakenPushNotification)
            ->dailyAt('20:00')
            ->timezone('UTC')
            ->name('ranking-overtaken-check')
            ->withoutOverlapping(10);

        // 7️⃣ Diaria (00:00 UTC): Eliminar grupos públicos expirados
        // Limpia automáticamente los grupos públicos que han pasado su fecha de expiración
        $schedule->command('groups:delete-expired')
            ->dailyAt('00:00')
            ->timezone('UTC')
            ->name('delete-expired-groups')
            ->withoutOverlapping(10)
            ->onSuccess(function () {
                Log::info('✅ delete-expired-groups completado: grupos públicos expirados eliminados');
            })
            ->onFailure(function ($exception) {
                Log::error('❌ delete-expired-groups falló', [
                    'error' => $exception->getMessage(),
                ]);
            });

        // 8️⃣ Semanal (domingos 04:30 Europe/Madrid): limpiar tokens push caducados
        $schedule->command('push:prune-subscriptions')
            ->weeklyOn(0, '04:30')
            ->timezone('Europe/Madrid')
            ->name('prune-push-subscriptions')
            ->withoutOverlapping(60)
            ->onOneServer();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
