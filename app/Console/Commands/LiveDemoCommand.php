<?php

namespace App\Console\Commands;

use App\Models\LiveSession;
use App\Support\LiveQuestionBank;
use Illuminate\Console\Command;

/**
 * C15: crea una sesion de ensayo del Desafio en vivo con las 12 preguntas del 13 dic. Solo local.
 */
class LiveDemoCommand extends Command
{
    protected $signature = 'live:demo {--title=Ensayo Desafio en vivo : Titulo de la sesion}';

    protected $description = 'Crea una sesion de ensayo del Desafio en vivo con las preguntas del 13 dic (solo local)';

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
        $result = LiveQuestionBank::seed($session);

        $this->info("Sesion creada: {$session->title} (id {$session->id}, {$result['created']} preguntas)");
        $this->line('Jugadores: '.route('live.show', $session->code));
        $this->line('Overlay:   '.route('live.overlay', ['code' => $session->code, 'key' => $session->overlay_key]));
        $this->line('Panel:     '.route('admin.live.edit', $session));
        $this->line('Trivia (1-7): se revelan solas. Prediccion (8-12): revelar a mano.');

        return self::SUCCESS;
    }
}
