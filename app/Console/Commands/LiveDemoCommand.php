<?php

namespace App\Console\Commands;

use App\Models\LiveQuestion;
use App\Models\LiveSession;
use Illuminate\Console\Command;

/**
 * C15: crea una sesion de ensayo del Desafio en vivo con 5 preguntas de futbol. Solo local.
 */
class LiveDemoCommand extends Command
{
    protected $signature = 'live:demo {--title=Ensayo Desafio en vivo : Titulo de la sesion}';

    protected $description = 'Crea una sesion de ensayo del Desafio en vivo con 5 preguntas (solo local)';

    private const QUESTIONS = [
        ['¿Qué selección ganó el Mundial 2022?', ['Francia', 'Argentina', 'Brasil', 'Croacia'], 20],
        ['¿Cuántos jugadores tiene un equipo en el campo?', ['10', '11', '12'], 15],
        ['¿Qué club tiene más Champions League?', ['Real Madrid', 'Milan', 'Bayern', 'Liverpool'], 20],
        ['¿Cuánto dura un partido sin prórroga?', ['80 minutos', '90 minutos'], 10],
        ['¿En qué país se juega el Mundial 2026 (uno de ellos)?', ['España', 'México', 'Italia', 'Japón'], 20],
    ];

    public function handle(): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error('live:demo solo se puede ejecutar en local.');

            return self::FAILURE;
        }

        $session = LiveSession::create([
            'title' => $this->option('title'),
            'starts_at' => now()->addHour(),
        ]);

        foreach (self::QUESTIONS as $i => [$text, $labels, $duration]) {
            $session->questions()->create([
                'position' => $i + 1,
                'text' => $text,
                'options' => LiveQuestion::optionsFromLabels($labels),
                'duration_s' => $duration,
            ]);
        }

        $this->info("Sesion creada: {$session->title} (id {$session->id})");
        $this->line('Jugadores: '.route('live.show', $session->code));
        $this->line('Overlay:   '.route('live.overlay', ['code' => $session->code, 'key' => $session->overlay_key]));
        $this->line('Panel:     '.route('admin.live.edit', $session));
        $this->line('Respuestas correctas: b (Argentina), b (11), a (Real Madrid), b (90), b (México)');

        return self::SUCCESS;
    }
}
