<?php

namespace App\Jobs;

use App\Models\Question;
use App\Services\GeminiService;
use App\Services\QuestionEvaluationService;
use App\Services\QuestionResultApplier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class VerifyAllQuestionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 900;

    public $tries = 3; // BUG #7 FIX: Retry on failure

    /** @var array<int> */
    protected array $matchIds;

    protected ?string $batchId;

    protected int $chunkSize;

    public function __construct(?array $matchIds = null, ?string $batchId = null, int $chunkSize = 50)
    {
        $this->matchIds = $matchIds ?? [];
        $this->batchId = $batchId;
        $this->chunkSize = $chunkSize;
    }

    public function handle(QuestionEvaluationService $evaluationService): void
    {
        Log::info('VerifyAllQuestionsJob started', [
            'batch_id' => $this->batchId,
            'match_ids' => $this->matchIds,
        ]);

        // ✅ OPTIMIZATION: Enable non-blocking mode to prevent long waits on rate limit
        GeminiService::setAllowBlocking(false);

        $processed = 0;
        $errors = 0;

        try {
            $query = Question::whereNull('result_verified_at')
                ->whereHas('football_match', function ($query) {
                    $query->whereIn('status', ['Match Finished', 'FINISHED', 'Finished']);
                })
                ->with(['football_match', 'options', 'answers']);

            if (! empty($this->matchIds)) {
                $query->whereIn('match_id', $this->matchIds);
            }

            $query->chunk($this->chunkSize, function ($questions) use ($evaluationService, &$processed, &$errors) {
                Log::info('VerifyAllQuestionsJob - processing chunk', [
                    'chunk_size' => $questions->count(),
                    'batch_id' => $this->batchId,
                ]);

                foreach ($questions as $question) {
                    try {
                        $this->processQuestion($question, $evaluationService);
                        $processed++;
                    } catch (Throwable $e) {
                        $errors++;
                        Log::error('VerifyAllQuestionsJob - failed to verify question', [
                            'question_id' => $question->id,
                            'batch_id' => $this->batchId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

            Log::info('VerifyAllQuestionsJob completed', [
                'batch_id' => $this->batchId,
                'processed_questions' => $processed,
                'errors' => $errors,
            ]);
        } catch (Throwable $e) {
            Log::error('VerifyAllQuestionsJob failed', [
                'batch_id' => $this->batchId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    protected function processQuestion(Question $question, QuestionEvaluationService $evaluationService): void
    {
        $match = $question->football_match;

        if (! $match || ! in_array($match->status, ['FINISHED', 'Match Finished', 'Finished'])) {
            Log::warning('VerifyAllQuestionsJob - match not ready for verification', [
                'question_id' => $question->id,
                'match_id' => $match?->id,
                'match_status' => $match?->status,
            ]);

            return;
        }

        $correctOptionIds = $evaluationService->evaluateQuestion($question, $match);

        // CRITICAL FIX: Don't mark as verified if evaluator returned empty array
        // This prevents "stuck" questions that failed evaluation from never being re-verified
        if (empty($correctOptionIds)) {
            Log::warning('VerifyAllQuestionsJob - evaluator returned no results (question will be re-tried)', [
                'question_id' => $question->id,
                'match_id' => $match->id,
            ]);

            return;
        }

        // CRITICAL FIX 2: Validate that at least one returned ID belongs to this question's options.
        // Gemini may return IDs from other questions; if none match, don't mark as verified.
        $questionOptionIds = $question->options->pluck('id')->toArray();
        $validCorrectOptionIds = array_intersect($correctOptionIds, $questionOptionIds);
        if (empty($validCorrectOptionIds)) {
            Log::warning('VerifyAllQuestionsJob - evaluator returned IDs not matching any option (Gemini hallucination?)', [
                'question_id' => $question->id,
                'match_id' => $match->id,
                'returned_ids' => $correctOptionIds,
                'question_option_ids' => $questionOptionIds,
            ]);

            return;
        }
        $correctOptionIds = $validCorrectOptionIds;

        // T64: opciones, puntos y group_user en una transaccion con lock de la pregunta.
        $result = app(QuestionResultApplier::class)->apply($question, $correctOptionIds);
        $updatedAnswers = $result['answers_updated'];
        $synced_points_count = $result['points_synced'];

        Log::info('VerifyAllQuestionsJob - question verified', [
            'question_id' => $question->id,
            'match_id' => $match->id,
            'answers_updated' => $updatedAnswers,
            'points_synced' => $synced_points_count,
        ]);
    }
}
