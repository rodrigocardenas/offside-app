<?php

namespace App\Console\Commands;

use App\Models\LiveSession;
use App\Support\LiveQuestionBank;
use Illuminate\Console\Command;

/**
 * C15 Enmienda 1: carga las preguntas del 13 dic en una sesion existente. Idempotente (no repite
 * textos ya cargados). En produccion pide confirmacion salvo --force.
 */
class LiveSeedQuestionsCommand extends Command
{
    protected $signature = 'live:seed-questions {code : Codigo de la sesion} {--force : Sin confirmacion en produccion}';

    protected $description = 'Carga las preguntas del directo del 13 dic en una sesion existente (idempotente)';

    public function handle(): int
    {
        $session = LiveSession::findByCode((string) $this->argument('code'));

        if (! $session) {
            $this->error('No existe una sesion con ese codigo.');

            return self::FAILURE;
        }

        if ($session->status === 'ended') {
            $this->error('La sesion ya termino.');

            return self::FAILURE;
        }

        if (app()->environment('production') && ! $this->option('force')
            && ! $this->confirm("Cargar las preguntas en \"{$session->title}\" ({$session->code}) en PRODUCCION?")) {
            $this->warn('Cancelado.');

            return self::FAILURE;
        }

        $result = LiveQuestionBank::seed($session);
        $this->info("{$session->code}: {$result['created']} preguntas creadas, {$result['skipped']} ya existian.");

        return self::SUCCESS;
    }
}
