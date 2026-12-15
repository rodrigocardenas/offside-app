<?php

namespace App\Support;

use App\Models\LiveQuestion;
use App\Models\LiveSession;

/**
 * C15 Enmienda 1: preguntas del directo del 13 dic (.claude-team/preguntas-live-13dic.md).
 * Trivia: correct_key fijada, 15 s, se revelan solas. Prediccion: sin correct_key, 25 s,
 * las revela el operador. La usan live:demo y live:seed-questions.
 */
class LiveQuestionBank
{
    public const TRIVIA_SECONDS = 15;

    public const PREDICTION_SECONDS = 25;

    /** @return array<int, array{text:string, options:array<int,string>, correct_key:?string, duration_s:int}> */
    public static function live13Dec(): array
    {
        $trivia = [
            ['¿Qué selección ganó el Mundial de Catar 2022?', ['Francia', 'Argentina', 'Brasil', 'Croacia'], 'b'],
            ['¿Qué club tiene más Champions League?', ['Real Madrid', 'Milan', 'Bayern', 'Liverpool'], 'a'],
            ['¿Quién es el máximo goleador histórico de la Champions?', ['Messi', 'Lewandowski', 'Cristiano Ronaldo', 'Raúl'], 'c'],
            ['¿Cuántos Balones de Oro tiene Messi?', ['6', '7', '8', '9'], 'c'],
            ['¿Quién ganó el Balón de Oro 2024?', ['Vinícius', 'Rodri', 'Bellingham', 'Haaland'], 'b'],
            ['¿En qué año ganó España su primer Mundial?', ['2006', '2010', '2014', '1982'], 'b'],
            ['¿Qué tres países organizaron el Mundial 2026?', ['EE.UU., México y Canadá', 'EE.UU., Brasil y México', 'Canadá, EE.UU. y Argentina'], 'a'],
        ];
        $prediction = [
            ['¿Habrá gol antes del minuto 30?', ['Sí', 'No']],
            ['¿Quién marca el primer gol?', ['Local', 'Visitante', 'Nadie']],
            ['¿Más o menos de 2,5 goles?', ['Más', 'Menos']],
            ['¿Habrá penal en el partido?', ['Sí', 'No']],
            ['¿Habrá tarjeta roja?', ['Sí', 'No']],
        ];

        return array_merge(
            array_map(fn ($q) => ['text' => $q[0], 'options' => $q[1], 'correct_key' => $q[2], 'duration_s' => self::TRIVIA_SECONDS], $trivia),
            array_map(fn ($q) => ['text' => $q[0], 'options' => $q[1], 'correct_key' => null, 'duration_s' => self::PREDICTION_SECONDS], $prediction),
        );
    }

    /**
     * Carga las preguntas en la sesion. Idempotente: no repite una pregunta con el mismo texto.
     *
     * @return array{created:int, skipped:int}
     */
    public static function seed(LiveSession $session): array
    {
        // T108: el texto antiguo con "penalti" cuenta como ya existente (evita duplicar al re-sembrar)
        $existing = $session->questions()->pluck('text')
            ->map(fn ($text) => str_ireplace('penalti', 'penal', (string) $text))->all();
        $position = (int) $session->questions()->max('position');
        $created = 0;
        $skipped = 0;

        foreach (self::live13Dec() as $question) {
            if (in_array($question['text'], $existing, true)) {
                $skipped++;

                continue;
            }

            $session->questions()->create([
                'position' => ++$position,
                'text' => $question['text'],
                'options' => LiveQuestion::optionsFromLabels($question['options']),
                'duration_s' => $question['duration_s'],
                'correct_key' => $question['correct_key'],
                'auto_reveal' => $question['correct_key'] !== null,
            ]);
            $created++;
        }

        return ['created' => $created, 'skipped' => $skipped];
    }
}
