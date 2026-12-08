<?php

namespace App\Services;

use App\Models\Question;
use App\Models\FootballMatch;
use Illuminate\Support\Facades\Log;

/**
 * Servicio de evaluación de respuestas a preguntas de predicción.
 * Reemplaza OpenAI con lógica determinística basada en datos del partido.
 *
 * Tipos soportados:
 * - winner: ¿Quién ganará? (Victoria home, Victoria away, Empate)
 * - first_goal: ¿Quién anotará el primer gol?
 * - cards: Tarjetas (amarillas, rojas)
 * - fouls: Faltas
 * - possession: Posesión de balón
 * - own_goal: Autogoles
 * - penalty_goal: Goles de penal
 * - free_kick_goal: Goles de tiro libre
 * - corner_goal: Goles de córner
 * - last_goal: Último gol del partido
 * - both_score: ¿Ambos equipos anotarán?
 * - exact_score: Score exacto
 * - goals_over_under: Goles over/under
 * - goal_before_minute: ¿Habrá gol antes del minuto X?
 */
class QuestionEvaluationService
{
    /**
     * ✅ DEDUPLICATION CACHE: Agrupa preguntas por (match_id, template_question_id)
     * para evitar verificaciones duplicadas.
     *
     * Clave: "match_id|template_id", Valor: IDs de opciones correctas
     */
    private array $templateResultsCache = [];

    /**
     * ✅ TEAM API IDS CACHE: Almacena los IDs de la API de los equipos para fuzzy matching
     * Clave: match_id, Valor: ['home_id' => int, 'away_id' => int]
     */
    private array $teamApiIdsCache = [];

    public function __construct()
    {
        $this->templateResultsCache = [];
    }

    /**
     * Evalúa una pregunta y determina las opciones correctas.
     *
     * @param Question $question Pregunta a evaluar
     * @param FootballMatch $match Partido finalizado con datos
     * @return array IDs de opciones correctas
     */
    public function evaluateQuestion(Question $question, FootballMatch $match): array
    {
        if (!in_array($match->status, ['FINISHED', 'Match Finished', 'Finished'])) {
            Log::warning('Match not finished', [
                'match_id' => $match->id,
                'status' => $match->status
            ]);
            return [];
        }

        // ✅ DEDUPLICATION CHECK: Si ya verificamos este template para este partido,
        // usa el resultado cacheado (mismo template = mismo resultado).
        // IMPORTANT: validate that the cached option IDs actually belong to THIS question's options.
        // Different groups share the same template_question_id but have different option IDs,
        // so we can only use the cache when the IDs match. Otherwise re-evaluate from scratch.
        if ($question->template_question_id) {
            $templateKey = "{$match->id}|{$question->template_question_id}";

            if (isset($this->templateResultsCache[$templateKey])) {
                $cachedIds = $this->templateResultsCache[$templateKey];
                $myOptionIds = $question->options->pluck('id')->toArray();
                $validCachedIds = array_values(array_intersect($cachedIds, $myOptionIds));

                if (!empty($validCachedIds)) {
                    Log::info('✅ Template result cached (deduplication hit)', [
                        'question_id' => $question->id,
                        'match_id' => $match->id,
                        'template_question_id' => $question->template_question_id,
                        'cached_result' => $validCachedIds,
                        'dedup_group' => $templateKey,
                    ]);
                    return $validCachedIds;
                }

                // Cached IDs belong to a different group's question — re-evaluate from scratch
                Log::info('⚠️ Template cache IDs mismatch (cross-group) — re-evaluating', [
                    'question_id' => $question->id,
                    'match_id' => $match->id,
                    'template_question_id' => $question->template_question_id,
                    'cached_ids' => $cachedIds,
                    'my_option_ids' => $myOptionIds,
                ]);
            }
        }

        // ⚠️ CHECK: Detectar si el partido tiene datos verificados o ficticios/fallback
        $hasVerifiedData = $this->hasVerifiedMatchData($match);

        if (!$hasVerifiedData) {
            Log::warning('Match has unverified/fictional data - skipping detailed event verification', [
                'match_id' => $match->id,
                'home_team' => $match->home_team,
                'away_team' => $match->away_team,
                'score' => $match->score,
                'statistics' => $match->statistics
            ]);
        }

        try {
            $questionText = strtolower($question->title);
            $correctOptions = [];
            $questionHandled = false;

            // Determinar tipo de pregunta (el orden del enrutado esta en resolveEvaluator)
            $evaluator = $this->resolveEvaluator($questionText);

            // ✅ BUG #8 PREVENTION: Check if this is an event-based question and events are missing
            // This prevents ANY event-based question from being marked with incorrect answers.
            // T46: lo decide el evaluador (los de marcador/estadisticas no necesitan events aunque digan "gol").
            $isEventBased = in_array($evaluator, self::EVENT_BASED_EVALUATORS, true);
            $hasEvents = !empty($this->parseEvents($match->events ?? []));

            if ($isEventBased && !$hasEvents) {
                Log::warning('⚠️  BUG #8 PREVENTION: Event-based question but no events available - will retry later', [
                    'question_id' => $question->id,
                    'question_text' => $question->title,
                    'match_id' => $match->id,
                    'match_name' => "{$match->home_team} vs {$match->away_team}",
                    'reason' => 'Question will NOT be marked as verified and will be retried when events are available'
                ]);
                // Return empty array so VerifyAllQuestionsJob skips this question
                return [];
            }

            $questionHandled = $evaluator !== self::EVALUATOR_UNKNOWN;

            $correctOptions = match ($evaluator) {
                'clean_sheet' => $this->evaluateCleanSheet($question, $match),
                'var_goal' => $this->evaluateVarDisallowedGoal($question, $match),
                'total_cards' => $this->evaluateTotalCards($question, $match),
                'missed_penalty' => $this->evaluateMissedPenalty($question, $match),
                'corners_more' => $this->evaluateMoreCorners($question, $match),
                'brace' => $this->evaluateBrace($question, $match),
                'comeback' => $this->evaluateComeback($question, $match),
                'winner' => $this->evaluateWinner($question, $match),
                'first_goal' => $this->evaluateFirstGoal($question, $match),
                'late_goal' => $this->evaluateLateGoal($question, $match),
                'goal_before_minute' => $this->evaluateGoalBeforeMinute($question, $match, $this->extractMinuteThreshold($questionText) ?? 15),
                'last_goal' => $this->evaluateLastGoal($question, $match),
                'fouls' => $this->evaluateFouls($question, $match),
                'yellow_cards' => $this->evaluateYellowCards($question, $match),
                'red_cards' => $this->evaluateRedCards($question, $match),
                'own_goal' => $this->evaluateOwnGoal($question, $match),
                'penalty_count' => $this->evaluatePenaltyCount($question, $match),
                'penalty_goal' => $this->evaluatePenaltyGoal($question, $match),
                'free_kick_goal' => $this->evaluateFreeKickGoal($question, $match),
                'corner_goal' => $this->evaluateCornerGoal($question, $match),
                'goal_before_halftime' => $this->evaluateGoalBeforeHalftime($question, $match),
                'shots_on_target' => $this->evaluateShotsOnTarget($question, $match),
                'possession' => $this->evaluatePossession($question, $match),
                'both_score' => $this->evaluateBothScore($question, $match),
                'exact_score' => $this->evaluateExactScore($question, $match),
                'goals_over_under' => $this->evaluateGoalsOverUnder($question, $match),
                default => [],
            };

            if (! $questionHandled) {
                Log::warning('Unknown question type for evaluation', [
                    'question_id' => $question->id,
                    'question_text' => $question->title
                ]);
            }

            if (empty($correctOptions)) {
                Log::warning('No correct options found - cannot verify with available data', [
                    'question_id' => $question->id,
                    'question_text' => $question->title,
                    'match_id' => $match->id,
                    'match_name' => "{$match->home_team} vs {$match->away_team}",
                    'has_verified_data' => $hasVerifiedData,
                    'has_statistics' => !empty($match->statistics),
                    'has_events' => !empty($match->events),
                    'statistics_keys' => is_string($match->statistics) ? array_keys(json_decode($match->statistics, true) ?? []) : array_keys($match->statistics ?? []),
                ]);

            }

            // ✅ DEDUPLICATION: Cachear resultado para futuras preguntas del mismo template
            if ($question->template_question_id && !empty($correctOptions)) {
                $templateKey = "{$match->id}|{$question->template_question_id}";
                $this->templateResultsCache[$templateKey] = $correctOptions;

                Log::info('✅ Template result cached for deduplication', [
                    'question_id' => $question->id,
                    'match_id' => $match->id,
                    'template_question_id' => $question->template_question_id,
                    'result' => $correctOptions,
                    'dedup_group' => $templateKey,
                ]);
            }

            return $correctOptions;
        } catch (\Exception $e) {
            Log::error('Error evaluating question', [
                'question_id' => $question->id,
                'match_id' => $match->id,
                'error' => $e->getMessage()
            ]);
            return [];
        }
    }

    public const EVALUATOR_UNKNOWN = 'unknown';

    /**
     * Evaluadores que api-sports no puede resolver: sus events solo traen detail
     * Normal Goal / Own Goal / Penalty / Missed Penalty (ni tiro libre ni corner).
     */
    public const UNVERIFIABLE_EVALUATORS = ['free_kick_goal', 'corner_goal', self::EVALUATOR_UNKNOWN];

    /**
     * Evaluadores que necesitan events: sin events la pregunta no se verifica (BUG #8).
     * Los de marcador (winner, both_score, exact_score, goals_over_under, clean_sheet), los de
     * estadisticas nuevos (corners_more) y comeback (lo comprueba el mismo) no estan aqui.
     * fouls y shots_on_target siguen exigiendo events como antes (criterio conservador).
     */
    public const EVENT_BASED_EVALUATORS = [
        'first_goal', 'late_goal', 'goal_before_minute', 'last_goal', 'fouls', 'yellow_cards', 'red_cards',
        'own_goal', 'penalty_count', 'penalty_goal', 'free_kick_goal', 'corner_goal', 'goal_before_halftime',
        'shots_on_target', 'var_goal', 'total_cards', 'missed_penalty', 'brace',
    ];

    /** Evaluadores que dicen que jugador: con ellos "jugador" en el texto no impide verificar. */
    public const PLAYER_TEXT_EVALUATORS = ['brace'];

    /**
     * Elige el evaluador para el texto de una pregunta (o plantilla). El ORDEN importa:
     * - "ultimos 15 minutos" va antes que "gol antes del minuto X" (ambos llevan "15 minutos").
     * - "cuantos goles de penal" (recuento) va antes que "penal" (que equipo marca de penal).
     * - tiro libre / corner van antes que "penal" y que los genericos de goles.
     */
    public function resolveEvaluator(string $text): string
    {
        $text = mb_strtolower($text);

        $routes = [
            // Primero: lleva el nombre del equipo en el texto, que podria contener otras palabras clave.
            'clean_sheet' => fn () => $this->isQuestionAbout($text, 'sin recibir goles|sin recibir gol|portería a cero|porteria a cero|valla invicta'),
            'winner' => fn () => $this->isQuestionAbout($text, 'resultado|ganador|victoria|gana|ganará'),
            'var_goal' => fn () => $this->isQuestionAbout($text, 'por el var|anulará.*gol|anulara.*gol|gol.*anulado|gol anulado'),
            'first_goal' => fn () => $this->isQuestionAbout($text, 'primer gol|anotará.*primer'),
            'late_goal' => fn () => $this->isQuestionAbout($text, 'últimos.*15|ultimos.*15|últimos.*quince|ultimos.*quince|últimos.*minutos|ultimos.*minutos|late.*goal'),
            'goal_before_minute' => fn () => $this->isGoalBeforeMinuteQuestion($text),
            'last_goal' => fn () => $this->isQuestionAbout($text, 'ultimo gol|último gol|anotará.*último'),
            'fouls' => fn () => $this->isQuestionAbout($text, 'más.*faltas|faltas'),
            // Antes que amarillas/rojas: "¿Cuántas tarjetas habrá en total?"
            'total_cards' => fn () => $this->isQuestionAbout($text, 'cuántas tarjetas|cuantas tarjetas|tarjetas.*total|total.*tarjetas'),
            'yellow_cards' => fn () => $this->isQuestionAbout($text, 'tarjetas amarillas|amarillas'),
            'red_cards' => fn () => $this->isQuestionAbout($text, 'tarjetas rojas|rojas'),
            'own_goal' => fn () => $this->isQuestionAbout($text, 'autogol|auto gol'),
            // Antes que penalty_count/penalty_goal: "¿Habrá un penal fallado?" no pregunta por goles de penal.
            'missed_penalty' => fn () => $this->isQuestionAbout($text, 'penal fallado|penalti fallado|penales fallados|penaltis fallados|fallará.*penal|fallara.*penal|missed penalt'),
            'free_kick_goal' => fn () => $this->isQuestionAbout($text, 'tiro libre|free kick'),
            // Antes que corner_goal: cuantos corners saca cada equipo (statistics), no goles de corner.
            'corners_more' => fn () => $this->isQuestionAbout($text, 'más córners|mas córners|más corners|mas corners|más saques de esquina|mas saques de esquina'),
            'corner_goal' => fn () => $this->isQuestionAbout($text, 'córner|corner|tiro de esquina|saque de esquina'),
            'penalty_count' => fn () => $this->isQuestionAbout($text, 'cuántos.*penal|cuantos.*penal|how many.*penalt'),
            'penalty_goal' => fn () => $this->isQuestionAbout($text, 'penal|penalty'),
            'brace' => fn () => $this->isQuestionAbout($text, 'doblete|hat-trick|hat trick|triplete'),
            'comeback' => fn () => $this->isQuestionAbout($text, 'remontada|remontará|remontara|remontar'),
            'goal_before_halftime' => fn () => $this->isQuestionAbout($text, 'antes.*descanso|first.*half|primer.*tiempo|minuto.*45'),
            'shots_on_target' => fn () => $this->isQuestionAbout($text, 'tiros.*arco|shots.*target|remates.*portería|tiro al arco'),
            'possession' => fn () => $this->isQuestionAbout($text, 'posesión|possession'),
            'both_score' => fn () => $this->isQuestionAbout($text, 'ambos.*anotan|ambos.*marcan|marcarán ambos|marcaran ambos|anotarán ambos|anotaran ambos|both.*score'),
            'exact_score' => fn () => $this->isQuestionAbout($text, 'score.*exacto|exact|marcador'),
            'goals_over_under' => fn () => $this->isQuestionAbout($text, 'goles.*over|goles.*under|total.*goles|más.*goles|mas.*goles|menos.*goles'),
        ];

        foreach ($routes as $evaluator => $matches) {
            if ($matches()) {
                return $evaluator;
            }
        }

        return self::EVALUATOR_UNKNOWN;
    }

    /**
     * Verificable con datos de api-sports (score, events, statistics).
     * Las preguntas de "jugador" reciben opciones genericas (Jugador Local 1...) y no se pueden resolver.
     */
    public function isVerifiableText(string $text): bool
    {
        $evaluator = $this->resolveEvaluator($text);

        if (str_contains(mb_strtolower($text), 'jugador') && ! in_array($evaluator, self::PLAYER_TEXT_EVALUATORS, true)) {
            return false;
        }

        return ! in_array($evaluator, self::UNVERIFIABLE_EVALUATORS, true);
    }

    /**
     * Verifica si un partido tiene datos verificados (no ficticios/fallback)
     *
     * ✅ Datos verificados: API Football o Gemini con grounding
     * ❌ Datos ficticios: Fallback, random, sin verificación
     */
    private function hasVerifiedMatchData(FootballMatch $match): bool
    {
        // Verificar statistics JSON
        $statistics = is_string($match->statistics)
            ? json_decode($match->statistics, true)
            : $match->statistics;

        if (!is_array($statistics)) {
            return false;
        }

        // Si tiene source "Fallback" o "random" o "Simulated" → NO verificado
        $source = $statistics['source'] ?? '';
        if (stripos($source, 'fallback') !== false ||
            stripos($source, 'random') !== false ||
            stripos($source, 'simulated') !== false) {
            return false;
        }

        // Si tiene "verified" = false → NO verificado
        if (isset($statistics['verified']) && $statistics['verified'] === false) {
            return false;
        }

        // Si el source es API Football o Gemini → VERIFICADO
        if (stripos($source, 'api football') !== false ||
            stripos($source, 'gemini') !== false) {
            return true;
        }

        // Por defecto, si no hay información: NO es verificado
        return false;
    }

    /**
     * Verifica si una pregunta contiene ciertas palabras clave
     */
    private function isQuestionAbout(string $text, string $keywords): bool
    {
        $text = strtolower($text);
        $patterns = explode('|', strtolower($keywords));

        foreach ($patterns as $pattern) {
            $pattern = trim($pattern);

            if ($pattern === '') {
                continue;
            }

            $withPlaceholders = str_replace('.*', '{wildcard}', $pattern);
            $escaped = preg_quote($withPlaceholders, '/');
            $regexPattern = str_replace('\{wildcard\}', '.*', $escaped);

            if (@preg_match('/' . $regexPattern . '/u', $text)) {
                if (preg_match('/' . $regexPattern . '/u', $text)) {
                    return true;
                }
            } elseif (strpos($text, $pattern) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * TIPO: RESULTADO (Victoria home, Victoria away, Empate)
     */
    private function evaluateWinner(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $homeScore = $match->home_team_score ?? 0;
        $awayScore = $match->away_team_score ?? 0;

        $teamIds = $this->getTeamApiIds($match);
        $homeTeamId = $teamIds['home_id'] ?? null;
        $awayTeamId = $teamIds['away_id'] ?? null;

        foreach ($question->options as $option) {
            $optionText = strtolower(trim($option->text));

            $isHomeMatch = $this->teamNameMatches($optionText, $match->home_team, $homeTeamId);
            $isAwayMatch = $this->teamNameMatches($optionText, $match->away_team, $awayTeamId);

            // Victoria home
            if (($homeScore > $awayScore && $isHomeMatch) ||
                (strpos($optionText, 'victoria') !== false && $isHomeMatch)) {
                if ($homeScore > $awayScore) {
                    $correctOptionIds[] = $option->id;
                }
            }
            // Victoria away
            elseif (($awayScore > $homeScore && $isAwayMatch) ||
                    (strpos($optionText, 'victoria') !== false && $isAwayMatch)) {
                if ($awayScore > $homeScore) {
                    $correctOptionIds[] = $option->id;
                }
            }
            // Empate
            elseif ($homeScore === $awayScore && (strpos($optionText, 'empate') !== false || strpos($optionText, 'igualdad') !== false)) {
                $correctOptionIds[] = $option->id;
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: PRIMER GOL
     */
    private function evaluateFirstGoal(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $events = $this->parseEvents($match->events ?? [], $match);

        // Encontrar primer gol (excluyendo penales fallados)
        $firstGoalTeam = null;
        foreach ($events as $event) {
            // ✅ VALIDACIÓN MEJORADA: Usar isValidGoal() para excluir penales fallados
            if ($this->isValidGoal($event)) {
                $firstGoalTeam = $this->scoringTeamName($event, $match);
                break;
            }
        }

        if (!$firstGoalTeam) {
            // No hubo goles - buscar "Ninguno"
            foreach ($question->options as $option) {
                if (strpos(strtolower($option->text), 'ninguno') !== false) {
                    $correctOptionIds[] = $option->id;
                }
            }
            return $correctOptionIds;
        }

        // Obtener IDs de equipos para mejor matching
        $teamIds = $this->getTeamApiIds($match);
        $homeTeamId = $teamIds['home_id'] ?? null;
        $awayTeamId = $teamIds['away_id'] ?? null;

        // Determinar qué equipo anotó usando fuzzy matching + IDs
        $scoringTeamId = null;
        if ($this->teamNameMatches($firstGoalTeam, $match->home_team, $homeTeamId)) {
            $scoringTeamId = $homeTeamId;
        } elseif ($this->teamNameMatches($firstGoalTeam, $match->away_team, $awayTeamId)) {
            $scoringTeamId = $awayTeamId;
        }

        // Usar fuzzy matching para comparar contra opciones
        foreach ($question->options as $option) {
            // Intentar match por nombre
            if ($this->teamNameMatches($option->text, $firstGoalTeam)) {
                $correctOptionIds[] = $option->id;
            }
            // Si tenemos ID del equipo que anotó, también intentar match por ID
            elseif ($scoringTeamId !== null && preg_match('/\b' . preg_quote($scoringTeamId) . '\b/', $option->text)) {
                $correctOptionIds[] = $option->id;
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: GOL ANTES DEL MINUTO X
     */
    private function evaluateGoalBeforeMinute(Question $question, FootballMatch $match, int $thresholdMinutes): array
    {
        $correctOptionIds = [];
        $events = $this->parseEvents($match->events ?? [], $match);

        // Encontrar primer gol antes del umbral (excluyendo penales fallados)
        $firstGoalTeamBeforeThreshold = null;
        foreach ($events as $event) {
            // ✅ VALIDACIÓN MEJORADA: Usar isValidGoal() para excluir penales fallados
            if (!$this->isValidGoal($event)) {
                continue;
            }

            // ✅ ACTUALIZADO: 'minute' ya está normalizado en $event (en segundos o int)
            $minute = $event['minute'] ?? null;

            if ($minute === null) {
                continue;
            }

            if ($minute <= $thresholdMinutes) {
                $firstGoalTeamBeforeThreshold = $this->scoringTeamName($event, $match);
                break;
            }
        }

        if (!$firstGoalTeamBeforeThreshold) {
            // No hay gol antes del umbral - buscar "No"
            foreach ($question->options as $option) {
                if ($this->isNegativeOption(strtolower(trim($option->text)))) {
                    $correctOptionIds[] = $option->id;
                }
            }
            return $correctOptionIds;
        }

        // Opciones Sí/No ("¿Habrá al menos un gol en el primer tiempo?")
        $binaryResult = $this->resolveBinaryQuestionOptions($question, true);
        if (!empty($binaryResult)) {
            return $binaryResult;
        }

        // Hay gol antes del umbral - el event['team'] es el nombre del equipo (string)
        // Usar fuzzy matching para comparar contra opciones
        foreach ($question->options as $option) {
            if ($this->teamNameMatches($option->text, $firstGoalTeamBeforeThreshold)) {
                $correctOptionIds[] = $option->id;
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: ÚLTIMO GOL
     *
     * ✅ BUG FIX #8: CRITICAL FIX - Return empty array if events are missing
     * This prevents marking questions as verified when event data isn't available yet.
     * VerifyAllQuestionsJob will then skip the question and retry later.
     */
    private function evaluateLastGoal(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $events = $this->parseEvents($match->events ?? [], $match);

        // ✅ BUG FIX #8: PREVENTION - If events are missing, return empty array
        // This triggers VerifyAllQuestionsJob's protection: "if (empty($correctOptionIds)) return;"
        // The question will NOT be marked as verified and will be retried later
        if (empty($events)) {
            Log::warning('⚠️  BUG #8 PREVENTION: No events available - returning empty array to prevent incorrect verification', [
                'question_id' => $question->id,
                'match_id' => $match->id,
                'match_name' => "{$match->home_team} vs {$match->away_team}",
                'raw_events_length' => strlen($match->events ?? ''),
                'action' => 'Question will NOT be marked as verified and will be retried once events are available'
            ]);
            // ✅ CRITICAL: Return empty array, NOT array with "Ninguno"
            // This prevents VerifyAllQuestionsJob from marking the question as verified
            return [];
        }

        // Encontrar último gol (excluyendo penales fallados)
        $lastGoalTeam = null;
        foreach (array_reverse($events) as $event) {
            // ✅ VALIDACIÓN MEJORADA: Usar isValidGoal() para excluir penales fallados
            if ($this->isValidGoal($event)) {
                $lastGoalTeam = $this->scoringTeamName($event, $match);
                break;
            }
        }

        if (!$lastGoalTeam) {
            // No se encontró gol - marcar "Ninguno" como correcto
            foreach ($question->options as $option) {
                if (strpos(strtolower($option->text), 'ninguno') !== false) {
                    $correctOptionIds[] = $option->id;

                    // ✅ LOG when marking "Ninguno" as correct
                    Log::info('✅ Last goal evaluation: no valid goals found (but events exist), marking "Ninguno" as correct', [
                        'question_id' => $question->id,
                        'match_id' => $match->id,
                        'option_id' => $option->id,
                        'event_count' => count($events),
                    ]);
                }
            }
            return $correctOptionIds;
        }

        // El event['team'] es el nombre del equipo (string)
        foreach ($question->options as $option) {
            if (strpos(strtolower($option->text), strtolower($lastGoalTeam)) !== false) {
                $correctOptionIds[] = $option->id;

                // ✅ LOG: Confirm that we found the correct option
                Log::info('✅ Last goal evaluation: found matching option', [
                    'question_id' => $question->id,
                    'match_id' => $match->id,
                    'goal_team' => $lastGoalTeam,
                    'option_id' => $option->id,
                    'option_text' => $option->text
                ]);
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: FALTAS
     */
    private function evaluateFouls(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $stats = $this->parseStatistics($match->statistics ?? []);

        // statistics "Fouls" = faltas COMETIDAS. T46: "¿Cuál equipo recibirá más faltas?" -> las recibidas
        // por un equipo son las que comete su rival. Solo "cometerá/cometidas" usa las cometidas.
        $committedHome = $stats['home']['fouls'] ?? 0;
        $committedAway = $stats['away']['fouls'] ?? 0;
        $asksCommitted = str_contains(mb_strtolower((string) $question->title), 'comet');

        $homeFouls = $asksCommitted ? $committedHome : $committedAway;
        $awayFouls = $asksCommitted ? $committedAway : $committedHome;

        if ($homeFouls === 0 && $awayFouls === 0) {
            \Log::warning('No fouls data found for match', [
                'match_id' => $match->id,
                'stats' => $stats,
            ]);
        }

        foreach ($question->options as $option) {
            $optionText = strtolower(trim($option->text));

            if ($homeFouls > $awayFouls && strpos($optionText, strtolower($match->home_team)) !== false) {
                $correctOptionIds[] = $option->id;
            } elseif ($awayFouls > $homeFouls && strpos($optionText, strtolower($match->away_team)) !== false) {
                $correctOptionIds[] = $option->id;
            } elseif ($homeFouls === $awayFouls && strpos($optionText, 'ninguno') !== false) {
                $correctOptionIds[] = $option->id;
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: TARJETAS AMARILLAS
     */
    private function evaluateYellowCards(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $events = $this->parseEvents($match->events ?? [], $match);
        $questionText = strtolower($question->title ?? '');

        // event['team'] contiene el nombre del equipo (string), no HOME/AWAY
        $homeYellow = count(array_filter($events, fn($e) => $this->isCardEventOfType($e, 'YELLOW') && ($e['team'] ?? null) === $match->home_team));
        $awayYellow = count(array_filter($events, fn($e) => $this->isCardEventOfType($e, 'YELLOW') && ($e['team'] ?? null) === $match->away_team));
        $totalYellow = $homeYellow + $awayYellow;

        $threshold = $this->extractNumericValueFromText($questionText);
        $asksMoreThan = $this->referencesMoreThan($questionText);
        $asksLessThan = $this->referencesLessThan($questionText);

        if ($threshold !== null && ($asksMoreThan || $asksLessThan)) {
            $condition = $asksMoreThan ? $totalYellow > $threshold : $totalYellow < $threshold;
            $binaryResult = $this->resolveBinaryQuestionOptions($question, $condition);

            if (!empty($binaryResult)) {
                return $binaryResult;
            }
        }

        foreach ($question->options as $option) {
            $optionText = strtolower(trim($option->text));

            if ($homeYellow > $awayYellow && strpos($optionText, strtolower($match->home_team)) !== false) {
                $correctOptionIds[] = $option->id;
            } elseif ($awayYellow > $homeYellow && strpos($optionText, strtolower($match->away_team)) !== false) {
                $correctOptionIds[] = $option->id;
            } elseif ($homeYellow === $awayYellow && strpos($optionText, 'ninguno') !== false) {
                $correctOptionIds[] = $option->id;
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: TARJETAS ROJAS
     */
    private function evaluateRedCards(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $events = $this->parseEvents($match->events ?? [], $match);

        // event['team'] contiene el nombre del equipo (string), no HOME/AWAY
        $homeRed = count(array_filter($events, fn($e) => $this->isCardEventOfType($e, 'RED') && ($e['team'] ?? null) === $match->home_team));
        $awayRed = count(array_filter($events, fn($e) => $this->isCardEventOfType($e, 'RED') && ($e['team'] ?? null) === $match->away_team));

        foreach ($question->options as $option) {
            $optionText = strtolower(trim($option->text));

            if ($homeRed > $awayRed && strpos($optionText, strtolower($match->home_team)) !== false) {
                $correctOptionIds[] = $option->id;
            } elseif ($awayRed > $homeRed && strpos($optionText, strtolower($match->away_team)) !== false) {
                $correctOptionIds[] = $option->id;
            } elseif ($homeRed === $awayRed && strpos($optionText, 'ninguno') !== false) {
                $correctOptionIds[] = $option->id;
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: AUTOGOL
     */
    private function evaluateOwnGoal(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $events = $this->parseEvents($match->events ?? [], $match);

        // event['team'] contiene el nombre del equipo (string), no HOME/AWAY
        $homeOwnGoals = count(array_filter($events, fn($e) => $this->isOwnGoalEvent($e) && ($e['team'] ?? null) === $match->home_team));
        $awayOwnGoals = count(array_filter($events, fn($e) => $this->isOwnGoalEvent($e) && ($e['team'] ?? null) === $match->away_team));
        $hasOwnGoal = $homeOwnGoals > 0 || $awayOwnGoals > 0;

        $binaryResult = $this->resolveBinaryQuestionOptions($question, $hasOwnGoal);
        if (!empty($binaryResult)) {
            Log::info('✅ Own goal evaluation - binary result found', [
                'question_id' => $question->id,
                'hasOwnGoal' => $hasOwnGoal,
                'correct_option_ids' => $binaryResult
            ]);
            return $binaryResult;
        }

        // 🔧 FIX: Si resolveBinaryQuestionOptions retorna vacío, buscar explícitamente
        // "ninguno", "0", "no" cuando no hay autogoles
        if (!$hasOwnGoal) {
            foreach ($question->options as $option) {
                $optionText = strtolower(trim($option->text));

                // Buscar opciones que representen "no hay autogoles"
                if (strpos($optionText, 'ninguno') !== false ||
                    strpos($optionText, 'no') !== false ||
                    $optionText === '0') {
                    $correctOptionIds[] = $option->id;
                    Log::info('✅ Own goal evaluation - marking "ninguno" as correct', [
                        'question_id' => $question->id,
                        'option_text' => $option->text,
                        'option_id' => $option->id
                    ]);
                }
            }
        } else {
            foreach ($question->options as $option) {
                $optionText = strtolower(trim($option->text));

                if ($homeOwnGoals > 0 && strpos($optionText, strtolower($match->home_team)) !== false) {
                    $correctOptionIds[] = $option->id;
                } elseif ($awayOwnGoals > 0 && strpos($optionText, strtolower($match->away_team)) !== false) {
                    $correctOptionIds[] = $option->id;
                }
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: GOLES DE PENAL
     *
     * ✅ AHORA FUNCIONA: API Football PRO SÍ proporciona el campo 'detail' con "Penalty"
     *
     * Buscamos en el campo 'detail':
     * - "Penalty" → Gol de penal
     * - "Own Goal" → Autogol
     * - "Normal Goal" → Gol normal
     *
     * El campo 'detail' se captura desde API Football y se guarda en events.
     */
    private function evaluatePenaltyGoal(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $events = $this->parseEvents($match->events ?? [], $match);

        // Buscar penales en el campo 'detail' (ahora disponible)
        $homePenalty = 0;
        $awayPenalty = 0;
        $foundPenaltyData = false;

        foreach ($events as $event) {
            $type = strtoupper($event['type'] ?? '');
            $team = $event['team'] ?? null;
            $detail = strtolower($event['detail'] ?? '');

            // ✅ AHORA BUSCAMOS EN 'detail' (un "Missed Penalty" no es gol)
            if ($type === 'GOAL' && stripos($detail, 'penalty') !== false && $this->isValidGoal($event)) {
                $foundPenaltyData = true;
                if ($team === $match->home_team) {
                    $homePenalty++;
                } elseif ($team === $match->away_team) {
                    $awayPenalty++;
                }
            }
        }

        if ($foundPenaltyData) {
            \Log::info('✅ Penalty goals detected in events - using API Football detail field', [
                'question_id' => $question->id,
                'match_id' => $match->id,
                'home_penalties' => $homePenalty,
                'away_penalties' => $awayPenalty
            ]);
        } else {
            \Log::warning('Penalty goals NOT found in events - detail field may be empty', [
                'question_id' => $question->id,
                'match_id' => $match->id,
                'match' => "{$match->home_team} vs {$match->away_team}",
                'events_count' => count($events)
            ]);
        }

        $hasPenalty = $homePenalty > 0 || $awayPenalty > 0;

        $binaryResult = $this->resolveBinaryQuestionOptions($question, $hasPenalty);
        if (!empty($binaryResult)) {
            Log::info('✅ Penalty goal evaluation - binary result found', [
                'question_id' => $question->id,
                'hasPenalty' => $hasPenalty,
                'correct_option_ids' => $binaryResult
            ]);
            return $binaryResult;
        }

        // 🔧 FIX: Si resolveBinaryQuestionOptions retorna vacío, buscar explícitamente
        // "ninguno", "0", "no" cuando no hay penales
        if (!$hasPenalty) {
            foreach ($question->options as $option) {
                $optionText = strtolower(trim($option->text));

                // Buscar opciones que representen "no hay penales"
                if (strpos($optionText, 'ninguno') !== false ||
                    strpos($optionText, 'no') !== false ||
                    $optionText === '0') {
                    $correctOptionIds[] = $option->id;
                    Log::info('✅ Penalty goal evaluation - marking "ninguno" as correct', [
                        'question_id' => $question->id,
                        'option_text' => $option->text,
                        'option_id' => $option->id
                    ]);
                }
            }
        } else {
            foreach ($question->options as $option) {
                $optionText = strtolower(trim($option->text));

                if ($homePenalty > 0 && strpos($optionText, strtolower($match->home_team)) !== false) {
                    $correctOptionIds[] = $option->id;
                } elseif ($awayPenalty > 0 && strpos($optionText, strtolower($match->away_team)) !== false) {
                    $correctOptionIds[] = $option->id;
                }
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: CUANTOS GOLES DE PENAL (T45)
     * Opciones numericas: "Ninguno"/"0", "1", "2", "2 o más", "Más de 1", "3+".
     * Sin eventos no se verifica (BUG #8: lo corta evaluateQuestion antes).
     */
    private function evaluatePenaltyCount(Question $question, FootballMatch $match): array
    {
        $events = $this->parseEvents($match->events ?? [], $match);

        $penaltyGoals = count(array_filter($events, fn ($event) => $this->isValidGoal($event)
            && stripos((string) ($event['detail'] ?? ''), 'penalty') !== false));

        $correctOptionIds = [];

        foreach ($question->options as $option) {
            if ($this->numericOptionMatches(mb_strtolower(trim($option->text)), $penaltyGoals)) {
                $correctOptionIds[] = $option->id;
            }
        }

        return $correctOptionIds;
    }

    /**
     * ¿La opcion numerica incluye este valor? "ninguno"/"cero"/"0", "N", "N o más", "más de N", "N+", "menos de N".
     */
    private function numericOptionMatches(string $optionText, int $value): bool
    {
        if (preg_match('/\b(ninguno|ninguna|cero|none)\b/u', $optionText)) {
            return $value === 0;
        }

        if (! preg_match('/(\d+)/', $optionText, $m)) {
            return false;
        }

        $n = (int) $m[1];

        if (preg_match('/(más|mas|more) de\s*\d+/u', $optionText)) {
            return $value > $n;
        }

        if (preg_match('/menos de\s*\d+/u', $optionText)) {
            return $value < $n;
        }

        if (preg_match('/\d+\s*(o más|o mas|\+|or more)/u', $optionText)) {
            return $value >= $n;
        }

        return $value === $n;
    }

    // ---- T46: plantillas verificables nuevas --------------------------------------------------

    /**
     * "¿{{home_team}} terminará sin recibir goles?" -> Sí si el rival no marco (marcador final).
     * El equipo es el que aparece en el texto (local por defecto).
     */
    private function evaluateCleanSheet(Question $question, FootballMatch $match): array
    {
        if ($match->home_team_score === null || $match->away_team_score === null) {
            return [];
        }

        $title = mb_strtolower((string) $question->title);
        $isAway = ! str_contains($title, mb_strtolower((string) $match->home_team))
            && str_contains($title, mb_strtolower((string) $match->away_team));

        $conceded = $isAway ? (int) $match->home_team_score : (int) $match->away_team_score;

        return $this->resolveBinaryQuestionOptions($question, $conceded === 0);
    }

    /**
     * "¿Se anulará algún gol por el VAR?" -> events type Var con detail "Goal cancelled" / "Goal Disallowed ...".
     */
    private function evaluateVarDisallowedGoal(Question $question, FootballMatch $match): array
    {
        $events = $this->parseEvents($match->events ?? [], $match);

        $disallowed = collect($events)->contains(fn ($event) => ($event['type'] ?? '') === 'VAR'
            && preg_match('/goal\s*(cancel|disallow)/i', (string) ($event['detail'] ?? '')));

        return $this->resolveBinaryQuestionOptions($question, $disallowed);
    }

    /**
     * "¿Cuántas tarjetas habrá en total?" -> "Menos de 2" / "De 2 a 4" / "Más de 4".
     * Cuenta cada evento Card de ambos equipos (amarilla, roja y segunda amarilla: cada evento de la API = 1).
     */
    private function evaluateTotalCards(Question $question, FootballMatch $match): array
    {
        $events = $this->parseEvents($match->events ?? [], $match);
        $cards = count(array_filter($events, fn ($event) => ($event['type'] ?? '') === 'CARD'));

        return $this->rangeOptionsFor($question, $cards);
    }

    /**
     * "¿Habrá un penal fallado en el partido?" -> events Goal con detail "Missed Penalty" (incluye parados).
     */
    private function evaluateMissedPenalty(Question $question, FootballMatch $match): array
    {
        $events = $this->parseEvents($match->events ?? [], $match);

        $missed = collect($events)->contains(fn ($event) => ($event['type'] ?? '') === 'GOAL'
            && stripos((string) ($event['detail'] ?? ''), 'missed penalty') !== false);

        return $this->resolveBinaryQuestionOptions($question, $missed);
    }

    /**
     * "¿Qué equipo tendrá más córners?" -> statistics corner_kicks ("Corner Kicks"). null de la API = 0.
     * Sin el dato en las estadisticas no se verifica.
     */
    private function evaluateMoreCorners(Question $question, FootballMatch $match): array
    {
        $stats = $this->parseStatistics($match->statistics ?? []);

        if (! array_key_exists('corner_kicks', $stats['home'] ?? []) || ! array_key_exists('corner_kicks', $stats['away'] ?? [])) {
            return [];
        }

        $home = (int) ($stats['home']['corner_kicks'] ?? 0);
        $away = (int) ($stats['away']['corner_kicks'] ?? 0);

        return $this->teamOrDrawOptions($question, $match, $home <=> $away);
    }

    /**
     * "¿Algún jugador marcará doblete?" -> 2+ goles validos del mismo jugador (penal cuenta;
     * autogoles y penales fallados no).
     */
    private function evaluateBrace(Question $question, FootballMatch $match): array
    {
        $events = $this->parseEvents($match->events ?? [], $match);

        $goalsByPlayer = collect($events)
            ->filter(fn ($event) => $this->isValidGoal($event) && ! $this->isOwnGoalEvent($event))
            ->map(fn ($event) => mb_strtolower(trim((string) ($event['player'] ?? ''))))
            ->reject(fn ($player) => $player === '' || $player === 'unknown')
            ->countBy();

        return $this->resolveBinaryQuestionOptions($question, $goalsByPlayer->contains(fn ($goals) => $goals >= 2));
    }

    /**
     * "¿Habrá remontada?" -> el que perdia al descanso no pierde al final (empata o gana).
     * Empate al descanso -> No. El descanso se calcula con los goles de events hasta el minuto 45
     * (api-sports guarda time.elapsed: un 45+2 es 45). Si los events no cuadran con el marcador final, no se verifica.
     */
    private function evaluateComeback(Question $question, FootballMatch $match): array
    {
        if ($match->home_team_score === null || $match->away_team_score === null) {
            return [];
        }

        $finalHome = (int) $match->home_team_score;
        $finalAway = (int) $match->away_team_score;

        if ($finalHome + $finalAway === 0) {
            return $this->resolveBinaryQuestionOptions($question, false);
        }

        $goals = $this->attributedGoals($match);
        if ($goals === null) {
            return [];
        }

        $countFor = fn (string $side, ?int $untilMinute = null) => count(array_filter($goals, fn ($goal) => $goal['side'] === $side
            && ($untilMinute === null || $goal['minute'] <= $untilMinute)));

        if ($countFor('home') !== $finalHome || $countFor('away') !== $finalAway) {
            Log::warning('Comeback: los events no cuadran con el marcador final, no se verifica', [
                'question_id' => $question->id, 'match_id' => $match->id,
            ]);

            return [];
        }

        $htHome = $countFor('home', 45);
        $htAway = $countFor('away', 45);

        $comeback = ($htHome < $htAway && $finalHome >= $finalAway)
            || ($htAway < $htHome && $finalAway >= $finalHome);

        return $this->resolveBinaryQuestionOptions($question, $comeback);
    }

    /**
     * Goles validos con su equipo real: un autogol cuenta para el RIVAL del equipo del evento
     * (en api-sports el team de un "Own Goal" es el del jugador que lo marca).
     *
     * @return array<int, array{side: string, minute: int}>|null  null si falta el minuto o el equipo
     */
    private function attributedGoals(FootballMatch $match): ?array
    {
        $goals = [];

        foreach ($this->parseEvents($match->events ?? [], $match) as $event) {
            if (! $this->isValidGoal($event)) {
                continue;
            }

            $side = $this->scoringSide($event, $match);
            if ($side === null || $event['minute'] === null) {
                return null;
            }

            $goals[] = ['side' => $side, 'minute' => $event['minute']];
        }

        return $goals;
    }

    /**
     * Lado ('home'/'away') al que cuenta un gol, con la regla del autogol.
     */
    private function scoringSide(array $event, FootballMatch $match): ?string
    {
        $side = $this->sideOfTeam((string) ($event['team'] ?? ''), $match);

        if ($side === null || ! $this->isOwnGoalEvent($event)) {
            return $side;
        }

        return $side === 'home' ? 'away' : 'home';
    }

    /**
     * Nombre del equipo al que cuenta un gol (autogol -> rival). Si no se reconoce el equipo, el del evento.
     */
    private function scoringTeamName(array $event, FootballMatch $match): ?string
    {
        if (! $this->isOwnGoalEvent($event)) {
            return $event['team'] ?? null;
        }

        return match ($this->scoringSide($event, $match)) {
            'home' => $match->home_team,
            'away' => $match->away_team,
            default => $event['team'] ?? null,
        };
    }

    private function sideOfTeam(string $team, FootballMatch $match): ?string
    {
        $team = trim($team);

        if ($team === '') {
            return null;
        }

        if (strcasecmp($team, (string) $match->home_team) === 0) {
            return 'home';
        }

        if (strcasecmp($team, (string) $match->away_team) === 0) {
            return 'away';
        }

        if ($this->teamNameMatches($team, (string) $match->home_team)) {
            return 'home';
        }

        return $this->teamNameMatches($team, (string) $match->away_team) ? 'away' : null;
    }

    /**
     * Opciones {{home_team}} / Empate / {{away_team}}: $comparison = home <=> away.
     */
    private function teamOrDrawOptions(Question $question, FootballMatch $match, int $comparison): array
    {
        $correct = [];

        foreach ($question->options as $option) {
            $text = mb_strtolower(trim($option->text));
            $isDraw = preg_match('/\b(empate|igual|iguales|ninguno)\b/u', $text) === 1;

            if ($comparison === 0 && $isDraw) {
                $correct[] = $option->id;
            } elseif (! $isDraw && $comparison > 0 && $text === mb_strtolower(trim((string) $match->home_team))) {
                $correct[] = $option->id;
            } elseif (! $isDraw && $comparison < 0 && $text === mb_strtolower(trim((string) $match->away_team))) {
                $correct[] = $option->id;
            }
        }

        return $correct;
    }

    /**
     * Opciones de rango: "Menos de N", "De A a B", "Más de N", "N o más", "N o menos", "N".
     */
    private function rangeOptionsFor(Question $question, int $value): array
    {
        $correct = [];

        foreach ($question->options as $option) {
            $text = mb_strtolower(trim($option->text));

            if (preg_match('/de\s+(\d+)\s+a\s+(\d+)/u', $text, $m)) {
                $ok = $value >= (int) $m[1] && $value <= (int) $m[2];
            } elseif (preg_match('/(\d+)\s*o menos/u', $text, $m)) {
                $ok = $value <= (int) $m[1];
            } else {
                $ok = $this->numericOptionMatches($text, $value);
            }

            if ($ok) {
                $correct[] = $option->id;
            }
        }

        return $correct;
    }

    /**
     * TIPO: GOLES DE TIRO LIBRE
     */
    private function evaluateFreeKickGoal(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $events = $this->parseEvents($match->events ?? [], $match);

        // ✅ AHORA FUNCIONA: El campo 'detail' contiene "Free Kick"
        $homeFreeKick = 0;
        $awayFreeKick = 0;

        foreach ($events as $event) {
            $type = strtoupper($event['type'] ?? '');
            $team = $event['team'] ?? null;
            $detail = strtolower($event['detail'] ?? '');

            if ($type === 'GOAL' && stripos($detail, 'free kick') !== false) {
                if ($team === $match->home_team) {
                    $homeFreeKick++;
                } elseif ($team === $match->away_team) {
                    $awayFreeKick++;
                }
            }
        }

        $hasFreeKickGoal = $homeFreeKick > 0 || $awayFreeKick > 0;

        if ($hasFreeKickGoal) {
            \Log::info('Free kick goals detected in events', [
                'question_id' => $question->id,
                'match_id' => $match->id,
                'home_free_kicks' => $homeFreeKick,
                'away_free_kicks' => $awayFreeKick
            ]);
        }

        $binaryResult = $this->resolveBinaryQuestionOptions($question, $hasFreeKickGoal);
        if (!empty($binaryResult)) {
            Log::info('✅ Free kick goal evaluation - binary result found', [
                'question_id' => $question->id,
                'hasFreeKickGoal' => $hasFreeKickGoal,
                'correct_option_ids' => $binaryResult
            ]);
            return $binaryResult;
        }

        // 🔧 FIX: Si resolveBinaryQuestionOptions retorna vacío, buscar explícitamente
        // "ninguno", "0", "no" cuando no hay tiros libres
        if (!$hasFreeKickGoal) {
            foreach ($question->options as $option) {
                $optionText = strtolower(trim($option->text));

                // Buscar opciones que representen "no hay goles de tiro libre"
                if (strpos($optionText, 'ninguno') !== false ||
                    strpos($optionText, 'no') !== false ||
                    $optionText === '0') {
                    $correctOptionIds[] = $option->id;
                    Log::info('✅ Free kick goal evaluation - marking "ninguno" as correct', [
                        'question_id' => $question->id,
                        'option_text' => $option->text,
                        'option_id' => $option->id
                    ]);
                }
            }
        } else {
            foreach ($question->options as $option) {
                $optionText = strtolower(trim($option->text));

                if ($homeFreeKick > 0 && strpos($optionText, strtolower($match->home_team)) !== false) {
                    $correctOptionIds[] = $option->id;
                } elseif ($awayFreeKick > 0 && strpos($optionText, strtolower($match->away_team)) !== false) {
                    $correctOptionIds[] = $option->id;
                }
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: GOLES DE CÓRNER
     *
     * ✅ AHORA FUNCIONA: El campo 'detail' contiene "Corner"
     */
    private function evaluateCornerGoal(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $events = $this->parseEvents($match->events ?? [], $match);

        // ✅ AHORA BUSCAMOS EN 'detail' para "Corner"
        $homeCorner = 0;
        $awayCorner = 0;

        foreach ($events as $event) {
            $type = strtoupper($event['type'] ?? '');
            $team = $event['team'] ?? null;
            $detail = strtolower($event['detail'] ?? '');

            if ($type === 'GOAL' && stripos($detail, 'corner') !== false) {
                if ($team === $match->home_team) {
                    $homeCorner++;
                } elseif ($team === $match->away_team) {
                    $awayCorner++;
                }
            }
        }

        $hasCornerGoal = $homeCorner > 0 || $awayCorner > 0;

        if ($hasCornerGoal) {
            \Log::info('Corner goals detected in events', [
                'question_id' => $question->id,
                'match_id' => $match->id,
                'home_corners' => $homeCorner,
                'away_corners' => $awayCorner
            ]);
        }

        $binaryResult = $this->resolveBinaryQuestionOptions($question, $hasCornerGoal);
        if (!empty($binaryResult)) {
            Log::info('✅ Corner goal evaluation - binary result found', [
                'question_id' => $question->id,
                'hasCornerGoal' => $hasCornerGoal,
                'correct_option_ids' => $binaryResult
            ]);
            return $binaryResult;
        }

        // 🔧 FIX: Si resolveBinaryQuestionOptions retorna vacío, buscar explícitamente
        // "ninguno", "0", "no" cuando no hay goles de córner
        if (!$hasCornerGoal) {
            foreach ($question->options as $option) {
                $optionText = strtolower(trim($option->text));

                // Buscar opciones que representen "no hay goles de córner"
                if (strpos($optionText, 'ninguno') !== false ||
                    strpos($optionText, 'no') !== false ||
                    $optionText === '0') {
                    $correctOptionIds[] = $option->id;
                    Log::info('✅ Corner goal evaluation - marking "ninguno" as correct', [
                        'question_id' => $question->id,
                        'option_text' => $option->text,
                        'option_id' => $option->id
                    ]);
                }
            }
        } else {
            foreach ($question->options as $option) {
                $optionText = strtolower(trim($option->text));

                if ($homeCorner > 0 && strpos($optionText, strtolower($match->home_team)) !== false) {
                    $correctOptionIds[] = $option->id;
                } elseif ($awayCorner > 0 && strpos($optionText, strtolower($match->away_team)) !== false) {
                    $correctOptionIds[] = $option->id;
                }
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: POSESIÓN DE BALÓN
     */
    private function evaluatePossession(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $stats = $this->parseStatistics($match->statistics ?? []);

        // ✅ OPTIMIZACIÓN: Buscar posesión en múltiples formatos (nuevo y viejo)
        $homePossession = $stats['possession_home']
            ?? $stats['possession']['home_percentage']
            ?? $stats['home']['possession']
            ?? 50;
        $awayPossession = $stats['possession_away']
            ?? $stats['possession']['away_percentage']
            ?? $stats['away']['possession']
            ?? 50;
        $questionText = strtolower($question->title ?? '');

        $threshold = $this->extractNumericValueFromText($questionText);
        $asksMoreThan = $this->referencesMoreThan($questionText);
        $asksLessThan = $this->referencesLessThan($questionText);

        $targetTeam = null;
        if ($this->teamNameMatches($questionText, $match->home_team)) {
            $targetTeam = 'home';
        } elseif ($this->teamNameMatches($questionText, $match->away_team)) {
            $targetTeam = 'away';
        }

        if ($targetTeam && $threshold !== null && ($asksMoreThan || $asksLessThan)) {
            $teamPossession = $targetTeam === 'home' ? $homePossession : $awayPossession;
            $condition = $asksMoreThan ? $teamPossession > $threshold : $teamPossession < $threshold;

            $binaryResult = $this->resolveBinaryQuestionOptions($question, $condition);
            if (!empty($binaryResult)) {
                return $binaryResult;
            }
        }

        foreach ($question->options as $option) {
            $optionText = strtolower(trim($option->text));

            // Usar fuzzy matching para nombres de equipos
            if ($homePossession > $awayPossession && $this->teamNameMatches($optionText, $match->home_team)) {
                $correctOptionIds[] = $option->id;
            } elseif ($awayPossession > $homePossession && $this->teamNameMatches($optionText, $match->away_team)) {
                $correctOptionIds[] = $option->id;
            } elseif ($homePossession === $awayPossession) {
                // 🔧 FIX: Si hay empate en posesión, ambas opciones son correctas
                // porque ninguno tiene "más" posesión - son iguales
                if ($this->teamNameMatches($optionText, $match->home_team) ||
                    $this->teamNameMatches($optionText, $match->away_team)) {
                    $correctOptionIds[] = $option->id;
                }
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: AMBOS EQUIPOS ANOTAN
     */
    private function evaluateBothScore(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $homeScore = $match->home_team_score ?? 0;
        $awayScore = $match->away_team_score ?? 0;

        $bothScored = $homeScore > 0 && $awayScore > 0;

        foreach ($question->options as $option) {
            $optionText = strtolower(trim($option->text));

            if ($bothScored && (strpos($optionText, 'sí') !== false || strpos($optionText, 'si') !== false)) {
                $correctOptionIds[] = $option->id;
            } elseif (!$bothScored && (strpos($optionText, 'no') !== false)) {
                $correctOptionIds[] = $option->id;
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: SCORE EXACTO (ej: "2-1", "3-0")
     */
    private function evaluateExactScore(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $homeScore = (int) ($match->home_team_score ?? 0);
        $awayScore = (int) ($match->away_team_score ?? 0);
        $otherOptionIds = [];

        foreach ($question->options as $option) {
            $optionText = trim($option->text);

            // Marcador de la opcion: "2-1", "2 - 1" o "{{home}} 2-1 {{away}}" (sin confundir con cifras del nombre).
            if (preg_match('/(?<!\d)(\d+)\s*-\s*(\d+)(?!\d)/', $optionText, $m)) {
                if ((int) $m[1] === $homeScore && (int) $m[2] === $awayScore) {
                    $correctOptionIds[] = $option->id;
                }
            } elseif (preg_match('/\b(otro|otra|other)\b/iu', $optionText)) {
                $otherOptionIds[] = $option->id;
            }
        }

        // T46: "Otro resultado" es correcta si ningun marcador de la lista coincide.
        return $correctOptionIds !== [] ? $correctOptionIds : $otherOptionIds;
    }

    /**
     * TIPO: GOLES OVER/UNDER
     * Ej: "Más de 2 goles", "Menos de 3 goles"
     */
    private function evaluateGoalsOverUnder(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $totalGoals = ($match->home_team_score ?? 0) + ($match->away_team_score ?? 0);
        $questionText = strtolower($question->title ?? '');
        $questionThreshold = $this->extractNumericValueFromText($questionText);
        $questionAsksOver = $this->referencesMoreThan($questionText);
        $questionAsksUnder = $this->referencesLessThan($questionText);

        if ($questionThreshold !== null && ($questionAsksOver || $questionAsksUnder)) {
            $condition = $questionAsksOver ? $totalGoals > $questionThreshold : $totalGoals < $questionThreshold;
            $binaryResult = $this->resolveBinaryQuestionOptions($question, $condition);

            if (!empty($binaryResult)) {
                return $binaryResult;
            }
        }

        foreach ($question->options as $option) {
            $optionText = strtolower(trim($option->text));
            $threshold = $this->extractNumericValueFromText($optionText);

            if ($threshold === null) {
                continue;
            }

            // T46: "2 goles o menos" = como mucho 2 (no "menos de 2").
            if (preg_match('/\d+\s*goles?\s*o menos|\d+\s*o menos/u', $optionText)) {
                if ($totalGoals <= $threshold) {
                    $correctOptionIds[] = $option->id;
                }

                continue;
            }

            if ((strpos($optionText, 'over') !== false || strpos($optionText, 'más') !== false) && $totalGoals > $threshold) {
                $correctOptionIds[] = $option->id;
            } elseif ((strpos($optionText, 'under') !== false || strpos($optionText, 'menos') !== false) && $totalGoals < $threshold) {
                $correctOptionIds[] = $option->id;
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: GOL EN ÚLTIMOS 15 MINUTOS (Late Goal)
     * ✅ NUEVA: S1 - Gol en los últimos 15 minutos del partido
     *
     * Ejemplo: "¿Habrá gol en los últimos 15 minutos?"
     * Opciones: Sí/No o Equipo
     */
    private function evaluateLateGoal(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $events = $this->parseEvents($match->events ?? [], $match);

        // Buscar goles en los últimos 15 minutos (minuto >= 75, excluyendo penales fallados)
        $lateGoals = array_filter($events, fn($e) =>
            $this->isValidGoal($e) && ($e['minute'] ?? 0) >= 75
        );

        if (empty($lateGoals)) {
            // No hubo goles en últimos 15 minutos
            foreach ($question->options as $option) {
                if ($this->isNegativeOption(strtolower(trim($option->text)))) {
                    $correctOptionIds[] = $option->id;
                }
            }
            return $correctOptionIds;
        }

        // Hubo goles - intentar resolver como pregunta binaria (Sí/No)
        $binaryResult = $this->resolveBinaryQuestionOptions($question, true);
        if (!empty($binaryResult)) {
            return $binaryResult;
        }

        // Si no es binaria, buscar por equipo
        $firstLateGoal = array_values($lateGoals)[0];
        $scoringTeam = $this->scoringTeamName($firstLateGoal, $match);

        foreach ($question->options as $option) {
            if ($this->teamNameMatches($option->text, $scoringTeam)) {
                $correctOptionIds[] = $option->id;
            }
        }

        return $correctOptionIds;
    }

    /**
     * TIPO: GOL ANTES DEL DESCANSO (Goal Before Halftime)
     * ✅ NUEVA: S5 - Gol antes del minuto 45 (primer tiempo)
     *
     * Ejemplo: "¿Habrá gol en el primer tiempo?"
     * Opciones: Sí/No
     */
    private function evaluateGoalBeforeHalftime(Question $question, FootballMatch $match): array
    {
        // Reutilizar el método existente con threshold de 45
        return $this->evaluateGoalBeforeMinute($question, $match, 45);
    }

    /**
     * TIPO: TIROS AL ARCO (Shots on Target)
     * ✅ NUEVA: S2 - Cuál equipo tuvo más tiros al arco
     *
     * Ejemplo: "¿Cuál equipo tuvo más tiros al arco?"
     * Opciones: Home/Away
     * Datos: statistics.home.shots_on_target, statistics.away.shots_on_target
     */
    private function evaluateShotsOnTarget(Question $question, FootballMatch $match): array
    {
        $correctOptionIds = [];
        $statistics = $this->parseStatistics($match->statistics ?? []);

        // Obtener tiros al arco por equipo
        $homeShotsOnTarget = $statistics['home']['shots_on_target'] ?? 0;
        $awayShotsOnTarget = $statistics['away']['shots_on_target'] ?? 0;

        // Si no hay datos de tiros al arco, retornar vacío
        if ($homeShotsOnTarget === 0 && $awayShotsOnTarget === 0) {
            Log::warning('No shots on target data available', [
                'question_id' => $question->id,
                'match_id' => $match->id,
                'statistics_keys' => array_keys($statistics['home'] ?? [])
            ]);
            return $correctOptionIds;
        }

        // Comparar y encontrar opciones correctas
        foreach ($question->options as $option) {
            $optionText = strtolower(trim($option->text));

            if ($homeShotsOnTarget > $awayShotsOnTarget) {
                if ($this->teamNameMatches($optionText, $match->home_team)) {
                    $correctOptionIds[] = $option->id;
                }
            } elseif ($awayShotsOnTarget > $homeShotsOnTarget) {
                if ($this->teamNameMatches($optionText, $match->away_team)) {
                    $correctOptionIds[] = $option->id;
                }
            } elseif ($homeShotsOnTarget === $awayShotsOnTarget && strpos($optionText, 'igual') !== false) {
                // Si son iguales, buscar opción "Igual" o "Same amount"
                $correctOptionIds[] = $option->id;
            }
        }

        return $correctOptionIds;
    }

    /**
     * Determina si la pregunta habla de gol antes de cierto minuto
     */
    private function isGoalBeforeMinuteQuestion(string $questionText): bool
    {
        return strpos($questionText, 'gol') !== false &&
            (strpos($questionText, 'antes') !== false || strpos($questionText, 'primeros') !== false) &&
            (strpos($questionText, 'minuto') !== false || strpos($questionText, 'minutos') !== false);
    }

    /**
     * ✅ BUG #8 PREVENTION: Detecta si una pregunta está basada en eventos
     *
     * Las preguntas basadas en eventos son vulnerables a verificación prematura
     * porque pueden retornar respuestas por defecto cuando los eventos no existen.
     *
     * Si los eventos no están disponibles, esta pregunta debe retornar []
     * para que VerifyAllQuestionsJob la reintente más tarde.
     */
    private function isEventBasedQuestion(string $questionText): bool
    {
        $eventKeywords = [
            'gol', 'primer gol', 'ultimo gol', 'autogol', 'penal', 'tiro libre', 'córner', 'corner',
            'tarjetas', 'amarillas', 'rojas', 'faltas', 'tiros al arco', 'shots on target', 'remates'
        ];

        $questionLower = strtolower($questionText);

        foreach ($eventKeywords as $keyword) {
            if (strpos($questionLower, $keyword) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extrae el minuto objetivo desde el texto de la pregunta
     */
    private function extractMinuteThreshold(string $questionText): ?int
    {
        if (preg_match("/(\\d+)\\s*(?:minuto|minutos|′|'|’)/u", $questionText, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    private function parseMinuteValue($minute): ?int
    {
        if ($minute === null || $minute === '') {
            return null;
        }

        if (is_numeric($minute)) {
            return (int) $minute;
        }

        if (is_string($minute)) {
            $value = trim($minute);

            if ($value === '') {
                return null;
            }

            if (preg_match('/(\d+)\s*\+\s*(\d+)/', $value, $matches)) {
                return (int) $matches[1] + (int) $matches[2];
            }

            if (preg_match('/(\d+)/', $value, $matches)) {
                return (int) $matches[1];
            }
        }

        return null;
    }

    private function resolveBinaryQuestionOptions(Question $question, bool $condition): array
    {
        $resolved = [];
        $hasBinaryOptions = false;

        foreach ($question->options as $option) {
            $optionText = strtolower(trim($option->text));
            $isAffirmative = $this->isAffirmativeOption($optionText);
            $isNegative = $this->isNegativeOption($optionText);

            if (!$isAffirmative && !$isNegative) {
                continue;
            }

            $hasBinaryOptions = true;

            if ($condition && $isAffirmative) {
                $resolved[] = $option->id;
            } elseif (!$condition && $isNegative) {
                $resolved[] = $option->id;
            }
        }

        return $hasBinaryOptions ? $resolved : [];
    }

    private function extractNumericValueFromText(?string $text): ?float
    {
        if ($text === null) {
            return null;
        }

        if (preg_match('/(\d+\.?\d*)/', $text, $matches)) {
            return (float)$matches[1];
        }

        return null;
    }

    private function referencesMoreThan(string $text): bool
    {
        $text = strtolower($text);

        return strpos($text, 'más') !== false ||
            strpos($text, 'mas') !== false ||
            strpos($text, 'over') !== false ||
            strpos($text, 'supera') !== false ||
            strpos($text, 'mayor') !== false;
    }

    private function referencesLessThan(string $text): bool
    {
        $text = strtolower($text);

        return strpos($text, 'menos') !== false ||
            strpos($text, 'under') !== false ||
            strpos($text, 'inferior') !== false ||
            strpos($text, 'menor') !== false;
    }

    private function isCardEventOfType(array $event, string $expectedType): bool
    {
        if (($event['type'] ?? '') !== 'CARD') {
            return false;
        }

        $cardType = strtoupper($event['card'] ?? $event['detail'] ?? '');

        if ($cardType === strtoupper($expectedType)) {
            return true;
        }

        // Formato api-sports: "Yellow Card", "Red Card", "Second Yellow card" (= expulsion, cuenta como roja).
        $isSecondYellow = str_contains($cardType, 'SECOND') && str_contains($cardType, 'YELLOW');

        return match (strtoupper($expectedType)) {
            'YELLOW' => str_contains($cardType, 'YELLOW') && ! $isSecondYellow,
            'RED' => str_contains($cardType, 'RED') || $isSecondYellow,
            default => false,
        };
    }

    /**
     * Autogol en formato antiguo (type OWN_GOAL) o api-sports (type Goal, detail "Own Goal").
     * En api-sports el team del evento es el del jugador que marca en propia puerta.
     */
    private function isOwnGoalEvent(array $event): bool
    {
        return ($event['type'] ?? '') === 'OWN_GOAL'
            || (($event['type'] ?? '') === 'GOAL' && stripos((string) ($event['detail'] ?? ''), 'own goal') !== false);
    }

    /**
     * Valida si un evento es un gol válido (excluye penales fallados y otros casos inválidos)
     *
     * @param array $event El evento a validar
     * @return bool true si es un gol válido, false si es inválido (ej: Missed Penalty)
     */
    private function isValidGoal(array $event): bool
    {
        // Verificar que sea del tipo GOAL (case-insensitive: 'GOAL', 'Goal', 'goal')
        $type = strtoupper($event['type'] ?? '');
        if ($type !== 'GOAL') {
            return false;
        }

        // Excluir penales fallados
        $detail = strtolower($event['detail'] ?? '');
        if (stripos($detail, 'missed penalty') !== false) {
            return false;
        }

        // Excluir otros casos inválidos potenciales
        if (stripos($detail, 'missed') !== false && stripos($detail, 'penalty') !== false) {
            return false;
        }

        return true;
    }

    /**
     * Fuzzy matching: Intenta matchear un texto contra un nombre de equipo
     * Útil cuando hay variaciones en nombres (ej: "Manchester City" vs "Man City")
     *
     * @param string $optionText El texto de la opción de la pregunta
     * @param string $teamName El nombre del equipo
     * @param int|null $teamApiId Opcional: ID del equipo en la API para matching exacto
     * @return bool
     */
    private function teamNameMatches(string $optionText, string $teamName, ?int $teamApiId = null): bool
    {
        $optionLower = strtolower(trim($optionText));
        $teamLower = strtolower(trim($teamName));

        // Match exacto por nombre
        if ($optionLower === $teamLower) {
            return true;
        }

        // Contains check
        if (strpos($optionLower, $teamLower) !== false) {
            return true;
        }

        if (strpos($teamLower, $optionLower) !== false) {
            return true;
        }

        // Fuzzy: Levenshtein distance (para variaciones menores)
        // Si el error es menor al 30% de la longitud más larga, considerar match
        $maxLen = max(strlen($optionLower), strlen($teamLower));
        $distance = levenshtein($optionLower, $teamLower);
        $threshold = ceil($maxLen * 0.3);

        if ($distance <= $threshold && $distance > 0) {
            Log::debug('Fuzzy team name match', [
                'option' => $optionText,
                'team' => $teamName,
                'distance' => $distance,
                'threshold' => $threshold,
                'method' => 'levenshtein'
            ]);
            return true;
        }

        // Si se proporciona API ID, intentar buscar si la opción contiene números (como IDs)
        if ($teamApiId !== null) {
            // Buscar números en la opción de texto y compararlos
            if (preg_match('/\b' . preg_quote($teamApiId) . '\b/', $optionText)) {
                Log::debug('Team ID match found', [
                    'option' => $optionText,
                    'team_api_id' => $teamApiId
                ]);
                return true;
            }
        }

        return false;
    }

    private function isAffirmativeOption(string $optionText): bool
    {
        return strpos($optionText, 'sí') !== false ||
            strpos($optionText, 'si') !== false ||
            strpos($optionText, 'yes') !== false;
    }

    private function isNegativeOption(string $optionText): bool
    {
        return strpos($optionText, 'no') !== false ||
            strpos($optionText, 'ninguno') !== false ||
            strpos($optionText, 'ninguna') !== false;
    }

    /**
     * Parsea eventos JSON del partido
     */
    private function parseEvents($events, ?FootballMatch $match = null): array
    {
        if (is_string($events)) {
            $events = json_decode($events, true) ?? [];
        }

        if (!is_array($events)) {
            return [];
        }

        // ✅ NORMALIZAR eventos para manejar múltiples formatos
        return array_map(fn($event) => $this->normalizeEvent($event, $match), $events);
    }

    /**
     * Normaliza eventos de diferentes formatos a un formato estándar.
     *
     * Formatos soportados:
     * - Antiguo: {'minute': '15', 'type': 'GOAL', 'team': 'HOME', ...}
     * - Nuevo (API Football): {'time': 16, 'type': 'Goal', 'team': 'Inter', ...}
     *
     * Retorna formato estándar: {'minute': 15, 'type': 'GOAL', 'team': 'equipo_name', ...}
     */
    private function normalizeEvent(array $event, ?FootballMatch $match = null): array
    {
        $team = $event['team'] ?? null;
        
        if ($match && $team) {
            $teamUpper = strtoupper(trim($team));
            if ($teamUpper === 'HOME') {
                $team = $match->home_team;
            } elseif ($teamUpper === 'AWAY') {
                $team = $match->away_team;
            }
        }
        
        return [
            // Normalizar minuto (puede ser 'minute' o 'time', string o int)
            'minute' => $this->parseMinuteValue($event['minute'] ?? $event['time'] ?? null),
            // Normalizar tipo de evento a UPPERCASE
            'type' => strtoupper($event['type'] ?? ''),
            // Mantener el equipo tal cual, con transformación si era HOME/AWAY y teníamos match
            'team' => $team,
            // Campos adicionales opcionales
            'player' => $event['player'] ?? null,
            'detail' => $event['detail'] ?? null,
            'assist' => $event['assist'] ?? null,
        ];
    }

    /**
     * Parsea estadísticas JSON del partido
     */
    private function parseStatistics($statistics): array
    {
        if (is_string($statistics)) {
            $statistics = json_decode($statistics, true) ?? [];
        }

        if (!is_array($statistics)) {
            return ['home' => [], 'away' => []];
        }

        // Si tiene estructura "teams" (nombre de equipos como keys)
        if (isset($statistics['teams']) && is_array($statistics['teams'])) {
            $teams = array_values($statistics['teams']);
            if (count($teams) >= 2) {
                return [
                    'home' => $teams[0],
                    'away' => $teams[1],
                    'possession_home' => $this->extractPercentage($teams[0]['possession'] ?? null),
                    'possession_away' => $this->extractPercentage($teams[1]['possession'] ?? null),
                ];
            }
        }

        $result = [
            'home' => $statistics['home'] ?? [],
            'away' => $statistics['away'] ?? []
        ];

        $metrics = ['possession', 'fouls', 'passes', 'shots', 'yellow_cards', 'red_cards'];
        foreach ($metrics as $metric) {
            // Dos formatos posibles: "home_metric" o "metric_home"
            $homeKey1 = 'home_' . $metric;
            $homeKey2 = $metric . '_home';
            $awayKey1 = 'away_' . $metric;
            $awayKey2 = $metric . '_away';

            if (!isset($result['home'][$metric])) {
                if (isset($statistics[$homeKey1])) {
                    $result['home'][$metric] = $statistics[$homeKey1];
                } elseif (isset($statistics[$homeKey2])) {
                    $result['home'][$metric] = $statistics[$homeKey2];
                }
            }

            if (!isset($result['away'][$metric])) {
                if (isset($statistics[$awayKey1])) {
                    $result['away'][$metric] = $statistics[$awayKey1];
                } elseif (isset($statistics[$awayKey2])) {
                    $result['away'][$metric] = $statistics[$awayKey2];
                }
            }
        }

        // Garantizar que los valores principales estén disponibles también en el nivel raíz
        $result['possession_home'] = $result['possession_home']
            ?? $this->extractPercentage($result['home']['possession'] ?? null)
            ?? null;
        $result['possession_away'] = $result['possession_away']
            ?? $this->extractPercentage($result['away']['possession'] ?? null)
            ?? null;

        return $result;
    }

    private function extractPercentage($value): ?float
    {
        if ($value === null) {
            return null;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        if (is_string($value)) {
            return (float) str_replace('%', '', $value);
        }
        return null;
    }

    /**
     * ✅ Obtiene estadísticas de deduplicación (cache hits)
     * Útil para monitoreo y debugging
     */
    public function getDeduplicationStats(): array
    {
        return [
            'template_cache_size' => count($this->templateResultsCache),
            'cached_templates' => array_keys($this->templateResultsCache),
            'template_results' => $this->templateResultsCache,
        ];
    }

    /**
     * ✅ Limpia el cache de deduplicación
     * Útil entre diferentes batch jobs o cuando hay cambios en datos
     */
    public function clearDeduplicationCache(): void
    {
        $this->templateResultsCache = [];
        Log::info('✅ Template deduplication cache cleared');
    }

    /**
     * Obtiene los IDs de la API de los equipos (home y away)
     * Cachea el resultado para evitar múltiples consultas
     *
     * @return array|null ['home_id' => int, 'away_id' => int] o null si no están disponibles
     */
    private function getTeamApiIds(FootballMatch $match): ?array
    {
        // Verificar caché
        if (isset($this->teamApiIdsCache[$match->id])) {
            return $this->teamApiIdsCache[$match->id];
        }

        try {
            // Cargar los equipos con sus IDs externos
            $homeTeam = $match->homeTeam()->first();
            $awayTeam = $match->awayTeam()->first();

            if (!$homeTeam || !$awayTeam || !$homeTeam->external_id || !$awayTeam->external_id) {
                return null;
            }

            $ids = [
                'home_id' => (int) $homeTeam->external_id,
                'away_id' => (int) $awayTeam->external_id,
            ];

            // Cachear
            $this->teamApiIdsCache[$match->id] = $ids;

            return $ids;
        } catch (\Exception $e) {
            Log::debug('Could not load team API IDs', [
                'match_id' => $match->id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Evalúa una pregunta de tipo 'quiz'.
     *
     * Las preguntas quiz son de conocimiento general sin relación a partidos.
     * Se evalúan basándose en la opción marcada como correcta en el template.
     *
     * @param Question $question Pregunta de tipo quiz
     * @return bool True si la opción seleccionada es correcta
     */
    public function evaluateQuizQuestion(Question $question, ?int $selectedOptionId = null): bool
    {
        if ($question->type !== 'quiz') {
            Log::warning('evaluateQuizQuestion called with non-quiz question', [
                'question_id' => $question->id,
                'type' => $question->type
            ]);
            return false;
        }

        // Si no se proporciona selectedOptionId, significa que se está validando después que el usuario respondió
        if ($selectedOptionId === null) {
            return false;
        }

        // Obtener la opción seleccionada
        $selectedOption = \App\Models\QuestionOption::find($selectedOptionId);

        if (!$selectedOption || $selectedOption->question_id !== $question->id) {
            Log::warning('Invalid question option for quiz evaluation', [
                'question_id' => $question->id,
                'selected_option_id' => $selectedOptionId
            ]);
            return false;
        }

        // Retornar si la opción seleccionada es correcta
        return (bool) $selectedOption->is_correct;
    }

    /**
     * Obtiene la opción correcta de una pregunta quiz
     *
     * @param Question $question
     * @return \App\Models\QuestionOption|null
     */
    public function getQuizCorrectOption(Question $question): ?\App\Models\QuestionOption
    {
        if ($question->type !== 'quiz') {
            return null;
        }

        return $question->options()
            ->where('is_correct', true)
            ->first();
    }
}

