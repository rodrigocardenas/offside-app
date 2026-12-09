<?php

namespace App\Services;

use App\Models\Answer;
use App\Models\Question;
use App\Models\QuestionOption;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Aplica el resultado de una pregunta verificada (opciones correctas, puntos de las respuestas
 * y group_user.points) de forma atomica.
 *
 * T64: antes cada job calculaba el diff de puntos desde el points_earned que habia cargado al
 * empezar, asi que dos verificaciones concurrentes de la misma pregunta sumaban los puntos dos
 * veces. Aqui se bloquea la fila de la pregunta (lockForUpdate) dentro de una transaccion y el
 * diff se calcula desde las respuestas releidas con lock: la segunda ejecucion espera a que la
 * primera confirme, ve los puntos ya aplicados y su diff es 0. Una re-verificacion legitima
 * (resultado corregido) sigue aplicando solo la diferencia.
 */
class QuestionResultApplier
{
    /**
     * @param  array<int>  $correctOptionIds  ids ya validados contra las opciones de la pregunta
     * @return array{skipped: bool, answers_updated: int, points_synced: int, total_answers: int}
     */
    public function apply(Question $question, array $correctOptionIds): array
    {
        $correctOptionIds = array_map('intval', $correctOptionIds);
        $loadedUnverified = $question->result_verified_at === null;

        return DB::transaction(function () use ($question, $correctOptionIds, $loadedUnverified) {
            /** @var Question $locked */
            $locked = Question::whereKey($question->id)->lockForUpdate()->firstOrFail();

            // Otra ejecucion la verifico mientras evaluabamos: no tocar nada (claim perdido).
            // Las re-verificaciones legitimas ponen antes result_verified_at a null.
            if ($loadedUnverified && $locked->result_verified_at !== null) {
                Log::info('QuestionResultApplier - question already verified by a concurrent run, skipped', [
                    'question_id' => $locked->id,
                ]);
                $question->result_verified_at = $locked->result_verified_at;

                return ['skipped' => true, 'answers_updated' => 0, 'points_synced' => 0, 'total_answers' => 0];
            }

            $points = $locked->points ?? 300;

            foreach (QuestionOption::where('question_id', $locked->id)->get() as $option) {
                $option->is_correct = in_array((int) $option->id, $correctOptionIds, true);
                $option->save();
            }

            $answers = Answer::where('question_id', $locked->id)->lockForUpdate()->get();
            $memberIds = DB::table('group_user')
                ->where('group_id', $locked->group_id)
                ->whereIn('user_id', $answers->pluck('user_id'))
                ->pluck('user_id')
                ->flip();

            $answersUpdated = 0;
            $pointsSynced = 0;

            foreach ($answers as $answer) {
                $wasCorrect = $answer->is_correct;
                $oldPointsEarned = (int) $answer->points_earned;

                $answer->is_correct = in_array((int) $answer->question_option_id, $correctOptionIds, true);
                $answer->points_earned = $answer->is_correct ? $points : 0;
                $answer->save();

                $pointsDiff = (int) $answer->points_earned - $oldPointsEarned;
                if ($pointsDiff !== 0) {
                    if ($memberIds->has($answer->user_id)) {
                        $this->syncGroupUserPoints($answer->user_id, $locked->group_id, $pointsDiff);
                        $pointsSynced++;
                    } else {
                        Log::warning('QuestionResultApplier - user not member of group, points not synced', [
                            'user_id' => $answer->user_id,
                            'group_id' => $locked->group_id,
                            'question_id' => $locked->id,
                        ]);
                    }
                }

                if ($wasCorrect !== $answer->is_correct) {
                    $answersUpdated++;
                }
            }

            $locked->result_verified_at = now();
            $locked->save();

            // Mantener coherente el modelo que tiene el llamante.
            $question->result_verified_at = $locked->result_verified_at;

            return [
                'skipped' => false,
                'answers_updated' => $answersUpdated,
                'points_synced' => $pointsSynced,
                'total_answers' => $answers->count(),
            ];
        });
    }

    private function syncGroupUserPoints(int $userId, int $groupId, int $pointsDiff): void
    {
        $query = DB::table('group_user')->where('group_id', $groupId)->where('user_id', $userId);

        if ($pointsDiff > 0) {
            $query->increment('points', $pointsDiff);
        } else {
            $query->update(['points' => DB::raw('GREATEST(0, points - '.abs($pointsDiff).')')]);
        }
    }
}
