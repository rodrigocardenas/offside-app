<?php

namespace App\Jobs;

use App\Models\Question;
use App\Services\QuestionEvaluationService;
use App\Services\QuestionResultApplier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class VerifyQuestionResultsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 300; // 5 minutos

    public $tries = 3;

    /**
     * Execute the job.
     *
     * Evalúa preguntas de partidos finalizados usando lógica determinística
     * en lugar de OpenAI, asegurando resultados consistentes y predecibles.
     *
     * OPTIMIZACIÓN: Utiliza chunking para procesar de 50 en 50 y evitar
     * cargar todas las preguntas en memoria.
     */
    public function handle(QuestionEvaluationService $evaluationService)
    {
        Log::info('Iniciando verificación de resultados de preguntas (determinística - chunking)');

        $chunkSize = 50; // Procesar de 50 en 50 para evitar problemas de memoria
        $processedCount = 0;
        $errorCount = 0;

        // Usar chunking para procesar de manera más eficiente
        Question::whereNull('result_verified_at')
            ->whereHas('football_match', function ($query) {
                $query->whereIn('status', ['FINISHED', 'Match Finished', 'Finished']);
            })
            ->with('football_match', 'options', 'answers')
            ->chunk($chunkSize, function ($questions) use ($evaluationService, &$processedCount, &$errorCount) {

                Log::info('Procesando chunk de '.$questions->count().' preguntas');

                foreach ($questions as $question) {
                    try {
                        $match = $question->football_match;

                        if (! $match || ! in_array($match->status, ['FINISHED', 'Match Finished', 'Finished'])) {
                            Log::warning('Match not ready for evaluation', [
                                'question_id' => $question->id,
                                'match_id' => $match?->id,
                                'match_status' => $match?->status,
                            ]);

                            continue;
                        }

                        // Evaluar pregunta usando lógica determinística
                        $correctOptionIds = $evaluationService->evaluateQuestion($question, $match);

                        if (empty($correctOptionIds)) {
                            Log::warning('No correct options found for question — skipping to allow retry', [
                                'question_id' => $question->id,
                                'question_title' => $question->title,
                                'match_id' => $match->id,
                            ]);

                            // ✅ CRITICAL: Do NOT mark as verified when evaluator returns empty.
                            // Matches VerifyAllQuestionsJob behavior — question stays unverified
                            // so it will be retried on the next run.
                            continue;
                        }

                        // CRITICAL FIX: Validate returned IDs belong to this question's options.
                        // Gemini fallback may return IDs from other questions (hallucination).
                        $questionOptionIds = $question->options->pluck('id')->toArray();
                        $correctOptionIds = array_values(array_intersect($correctOptionIds, $questionOptionIds));
                        if (empty($correctOptionIds)) {
                            Log::warning('VerifyQuestionResultsJob - returned IDs do not match any option, skipping', [
                                'question_id' => $question->id,
                                'match_id' => $match->id,
                            ]);

                            continue;
                        }

                        // T64: opciones, puntos y group_user en una transaccion con lock de la pregunta.
                        $result = app(QuestionResultApplier::class)->apply($question, $correctOptionIds);
                        $updatedAnswers = $result['answers_updated'];

                        $processedCount++;

                        Log::info('Pregunta verificada correctamente', [
                            'question_id' => $question->id,
                            'question_type' => $question->type,
                            'question_title' => $question->title,
                            'match' => $match->home_team.' vs '.$match->away_team,
                            'correct_options_count' => count($correctOptionIds),
                            'answers_updated' => $updatedAnswers,
                            'total_answers' => $result['total_answers'],
                        ]);

                    } catch (\Exception $e) {
                        $errorCount++;
                        Log::error('Error al verificar resultados para la pregunta', [
                            'question_id' => $question->id,
                            'error' => $e->getMessage(),
                            'exception' => get_class($e),
                        ]);

                        continue;
                    }
                }
            });

        Log::info('Finalizada verificación de resultados de preguntas', [
            'total_processed' => $processedCount,
            'total_errors' => $errorCount,
        ]);
    }
}
