<?php

namespace App\Traits;

use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\FootballMatch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Models\TemplateQuestion;

trait HandlesQuestions
{
    protected function getMatchQuestions($group, $roles)
    {
        $matchQuestionsCacheKey = "group_{$group->id}_match_questions";
        return Cache::remember($matchQuestionsCacheKey, now()->addMinutes(5), function () use ($group, $roles) {
            // Grupo del Mundial: lógica especial (todas las predicciones de hoy + mañana)
            if ($group->is_world_cup) {
                return $this->processQuestions($this->fillWorldCupPredictiveQuestions($group));
            }

            $questions = $this->getExistingQuestions($group);

            // Verificar si hay partidos próximos disponibles
            $hasUpcomingMatches = $this->checkIfUpcomingMatchesExist($group);

            // Crear preguntas si no hay suficientes o si hay partidos disponibles y menos de 5 preguntas
            if ($questions->isEmpty() || ($hasUpcomingMatches && $questions->count() < 5)) {
                $createdQuestions = $this->fillGroupPredictiveQuestions($group);
                if ($createdQuestions && $createdQuestions->count() > $questions->count()) {
                    $questions = $createdQuestions;
                }
            }

            return $this->processQuestions($questions);
        });
    }

    protected function getSocialQuestion($group, $roles)
    {
        $socialQuestionCacheKey = "group_{$group->id}_social_question";
        return Cache::remember($socialQuestionCacheKey, now()->addMinutes(5), function () use ($group, $roles) {
            $question = Question::where('type', 'social')
                ->where('group_id', $group->id)
                ->where('available_until', '>', now())
                ->with([
                    'answers.user',
                    'answers.questionOption',
                    'options',
                    'templateQuestion' => function ($query) {
                        $query->with([
                            'userReactions' => function ($query) {
                                $query->where('user_id', auth()->id());
                            }
                        ]);
                    }
                ])
                ->first();

            if ($question && $question->id != 340) {
                $this->updateSocialQuestionOptions($question, $group);
            } else {
                $question = $this->createSocialQuestion($group);
            }

            return $question;
        });
    }

    private function createSocialQuestion($group) : ?Question
    {
        // create a question with type social using template question
        $templateQuestion = TemplateQuestion::query()
            ->where('type', 'social')
            ->whereNull('used_at')
            ->orderBy('is_featured', 'desc')
            ->orderBy('created_at', 'desc')
            ->first();

        if (!$templateQuestion) {
            return null;
        }

        $question = Question::create([
            'type' => 'social',
            'group_id' => $group->id,
            'template_question_id' => $templateQuestion->id,
            'available_until' => now()->addHours(24),
            'title' => $templateQuestion->text,
        ]);
        // set options
        foreach ($group->users as $user) {
            QuestionOption::create([
                'question_id' => $question->id,
                'text' => $user->name,
            ]);
        }

        return $question;
    }

    /**
     * 🎮 Obtiene preguntas de tipo quiz para mostrar en el grupo
     * Las preguntas quiz se cargan todas para que el usuario pueda responderlas
     * NO se cachean para mostrar respuestas actualizadas inmediatamente
     */
    protected function getQuizQuestions($group)
    {
        $questions = Question::where('type', 'quiz')
            ->where('group_id', $group->id)
            ->where('available_until', '>', now())
            ->with([
                'options',
                'answers' => function ($query) {
                    $query->where('user_id', auth()->id());
                }
            ])
            ->orderBy('created_at', 'asc')
            ->get();

        return $this->processQuestions($questions);
    }

    protected function getUserAnswers($group, $matchQuestions, $socialQuestion)
    {
        $userAnswersCacheKey = "user_{$group->id}_answers";
        return Cache::remember($userAnswersCacheKey, now()->addMinutes(5), function () use ($group, $matchQuestions, $socialQuestion) {
            $user = auth()->user();
            if (!$user) {
                return collect();
            }

            return $user->answers()
                ->whereIn('question_id', $matchQuestions->pluck('id'))
                ->when($socialQuestion, function ($query) use ($socialQuestion) {
                    $query->orWhere('question_id', $socialQuestion->id);
                })
                ->with(['questionOption', 'question'])
                ->get(['question_option_id', 'question_id', 'updated_at']);
        });
    }

    private function checkIfUpcomingMatchesExist($group)
    {
        // Comparar en UTC ya que los partidos están en UTC
        return FootballMatch::
            where('status', 'Not Started')
            ->where('date', '>=', now()->utc())
            ->where('date', '<=', now()->utc()->addDays(7))
            ->exists();
    }

    private function getExistingQuestions($group)
    {
        return Question::where('type', 'predictive')
            ->where('group_id', $group->id)
            ->where('available_until', '>', now()->subHours(4))
            ->with([
                'options',
                'answers.user',
                'answers.questionOption',
                'football_match',
                'templateQuestion' => function ($query) {
                    $query->with([
                        'userReactions' => function ($query) {
                            $query->where('user_id', auth()->id());
                        }
                    ]);
                }
            ])
            ->get();
    }

    private function processQuestions($questions)
    {
        $questions->each(function ($question) {
            if ($question->football_match) {
                $question->is_disabled = $question->football_match->status !== 'Not Started';
            } else {
                $question->is_disabled = $question->available_until->isPast();
            }

            $this->setQuestionModificationStatus($question);
        });

        // Ordenar: preguntas destacadas primero, luego el resto
        $sorted = $questions
            ->sortByDesc(function ($q) {
                return ($q->is_featured ?? false) ? 1 : 0;
            })
            ->unique('id')
            ->take(17);

        return $sorted;
    }

    private function setQuestionModificationStatus($question)
    {
        $userAnswer = $question->answers->where('user_id', auth()->id())->first();
        if ($userAnswer) {
            $question->can_modify = $question->football_match
                ? $question->football_match->status === 'Not Started' && (int) abs($userAnswer->created_at->diffInMinutes(now())) <= 5
                : $question->available_until->isFuture() && (int) abs($userAnswer->created_at->diffInMinutes(now())) <= 5;
        } else {
            $question->can_modify = $question->football_match
                ? $question->football_match->status === 'Not Started'
                : $question->available_until->isFuture();
        }
    }

    private function updateSocialQuestionOptions($question, $group)
    {
        if ($group->users->count() <= 4 && $question->id != 42) {
            foreach ($group->users as $user) {
                QuestionOption::updateOrCreate([
                    'question_id' => $question->id,
                    'text' => $user->name,
                ], [
                    'is_correct' => true
                ]);
            }
            $question->refresh();
            Cache::forget("group_{$group->id}_social_question");
        }
    }

    /**
     * Rellena las preguntas predictivas de un grupo hasta tener 5 vigentes.
     * Si no hay suficientes partidos, repite con el partido destacado.
     * Solo crea preguntas si hay menos de 5 vigentes.
     */
    public function fillGroupPredictiveQuestions($group)
    {
        // 1. Obtener preguntas predictivas vigentes
        $vigentes = \App\Models\Question::where('type', 'predictive')
            ->where('group_id', $group->id)
            ->where('available_until', '>', now())
            ->get();

        $faltantes = 5 - $vigentes->count();
        if ($faltantes <= 0) {
            return $vigentes;
        }

        // 2. Buscar partidos próximos en el calendario
        // IMPORTANTE: Los partidos están en UTC, así que comparamos con now()->utc()
        // 🎯 PRIORIZACIÓN: Usar orderByFeaturedTeams para ordenar por equipos destacados (Clásicos -> Derbis -> Otros)
        $matches = \App\Models\FootballMatch::where('status', 'Not Started')
            ->where('date', '>=', now()->utc())
            ->when($group->competition_id, fn ($query, $competitionId) => $query->where('football_matches.competition_id', $competitionId))
            ->withFeaturedTeam()
            ->orderByFeaturedTeams()  // 🆕 NUEVO: Scope que ordena por featured_priority DESC (1.0 -> 0.7 -> 0.3)
            ->get();

        // 3. Filtrar partidos que ya tengan pregunta vigente o reciente (últimas 24 horas) en el grupo
        // DEDUPLICATION FIX: Incluir preguntas expiradas en las últimas 24 horas
        // para evitar crear duplicadas cuando una pregunta recién expiró
        $matchesSinPregunta = $matches->filter(function($match) use ($group) {
            return !\App\Models\Question::where('type', 'predictive')
                ->where('group_id', $group->id)
                ->where('match_id', $match->id)
                ->where('created_at', '>', now()->subHours(24))
                ->exists();
        });

        // 4. Rotacion de plantillas (T45): activas, la menos usada en el grupo, sin repetir
        // en el mismo partido ni en el mismo lote.
        $selector = app(\App\Services\PredictiveTemplateSelector::class)->startBatch($group);

        $nuevas = collect();
        // 5. Crear preguntas para partidos próximos sin pregunta
        // Ahora $matchesSinPregunta ya viene ordenado por is_featured DESC, date ASC
        // por lo que la priorización ocurre naturalmente sin necesidad de lógica adicional
        foreach ($matchesSinPregunta as $match) {
            if ($faltantes <= 0) break;
            $plantilla = $selector->pick($match);
            if (!$plantilla) {
                continue;
            }
            $selector->markUsed($plantilla);
            $pregunta = $this->createQuestionFromTemplate($plantilla, $match, $group);
            if ($pregunta) {
                $nuevas->push($pregunta);
                $faltantes--;
            }
        }

        return $vigentes->merge($nuevas)->take(5);
    }

    /**
     * 🌍 Lógica especial del grupo del Mundial 2026.
     *
     * Crea (o recupera) una predicción por cada partido del Mundial que:
     *   - Sea "Not Started"
     *   - Se juegue HOY o MAÑANA (hora UTC)
     *
     * Utiliza exclusivamente el template_question con id 44
     * ("¿Cuál será el resultado del partido?") y no tiene límite de
     * 5 preguntas como los grupos normales.
     */
    public function fillWorldCupPredictiveQuestions($group)
    {
        /** @var \App\Models\TemplateQuestion|null */
        $template = \App\Models\TemplateQuestion::find(44);

        if (!$template) {
            Log::warning('fillWorldCupPredictiveQuestions: template_question id=44 no encontrado');
            return collect();
        }

        $startOfToday    = now()->utc()->startOfDay();
        $endOfTomorrow   = now()->utc()->addDay()->endOfDay();

        // Obtener competición WC
        $wcCompetition = \App\Models\Competition::where('type', 'WC')->first();

        // Partidos del Mundial de hoy y mañana que aún no han comenzado
        $matches = \App\Models\FootballMatch::where('status', 'Not Started')
            ->where('date', '>=', $startOfToday)
            ->where('date', '<=', $endOfTomorrow)
            ->when($wcCompetition, fn($q) => $q->where('competition_id', $wcCompetition->id))
            ->when(!$wcCompetition, fn($q) => $q->where('league', 'WC'))
            ->orderBy('date', 'asc')
            ->get();

        if ($matches->isEmpty()) {
            Log::info("fillWorldCupPredictiveQuestions: sin partidos WC para hoy/mañana", [
                'group_id' => $group->id,
            ]);
            // Devolver las preguntas vigentes que ya existen
            return \App\Models\Question::where('type', 'predictive')
                ->where('group_id', $group->id)
                ->where('available_until', '>', now()->subHours(4))
                ->with(['options', 'answers.user', 'answers.questionOption', 'football_match', 'templateQuestion'])
                ->get();
        }

        $preguntas = collect();

        foreach ($matches as $match) {
            // Usar firstOrCreate para evitar duplicados
            $question = \App\Models\Question::firstOrCreate(
                [
                    'match_id'            => $match->id,
                    'group_id'            => $group->id,
                    'template_question_id' => $template->id,
                ],
                [
                    'type'           => 'predictive',
                    'title'          => str_replace(
                        ['{{home_team}}', '{{away_team}}'],
                        [$match->home_team, $match->away_team],
                        $template->text
                    ),
                    'description'    => null,
                    'competition_id' => $match->competition_id,
                    'available_until' => $match->date->utc()->format('Y-m-d H:i:s'),
                    'points'         => 300,   // puntos fijos para todos los partidos del Mundial
                    'is_featured'    => true,
                ]
            );

            // Asegurar que las opciones existan
            if ($question->wasRecentlyCreated) {
                $rawOptions = is_string($template->options)
                    ? json_decode($template->options, true)
                    : (array) $template->options;

                foreach ($rawOptions as $opt) {
                    $optText = str_replace(
                        ['{{home_team}}', '{{away_team}}'],
                        [$match->home_team, $match->away_team],
                        $opt['text']
                    );
                    \App\Models\QuestionOption::firstOrCreate([
                        'question_id' => $question->id,
                        'text'        => $optText,
                    ], [
                        'is_correct' => false,
                    ]);
                }

                Log::info("fillWorldCupPredictiveQuestions: pregunta creada", [
                    'question_id' => $question->id,
                    'match'       => "{$match->home_team} vs {$match->away_team}",
                    'date'        => $match->date,
                ]);
            }

            $preguntas->push($question->load(['options', 'answers.user', 'answers.questionOption', 'football_match', 'templateQuestion']));
        }

        return $preguntas;
    }

    /**
     * Crea una pregunta desde una plantilla para un partido específico
     */
    protected function createQuestionFromTemplate($template, $match, $group)
    {
        try {
            if (!is_object($template)) {
                Log::warning('Template no es un objeto:', [
                    'template' => $template,
                    'match_id' => $match->id
                ]);
                return null;
            }

            if (!isset($template->text) || !isset($template->type) || !isset($template->options)) {
                Log::warning('Template incompleto:', [
                    'template' => $template,
                    'match_id' => $match->id
                ]);
                return null;
            }

            $questionText = str_replace(
                ['{{home_team}}', '{{away_team}}', '{{ home_team }}', '{{ away_team }}'],
                [$match->home_team, $match->away_team, $match->home_team, $match->away_team],
                $template->text
            );

            $options = collect($template->options)->map(function ($option) use ($match) {
                if (!isset($option['text'])) {
                    Log::warning('Opción sin texto:', [
                        'option' => $option,
                        'match_id' => $match->id
                    ]);
                    return null;
                }

                $optionText = str_replace(
                    ['{{home_team}}', '{{away_team}}', '{{ home_team }}', '{{ away_team }}'],
                    [$match->home_team, $match->away_team, $match->home_team, $match->away_team],
                    $option['text']
                );
                return [
                    'text' => $optionText,
                    'is_correct' => $option['is_correct'] ?? false
                ];
            })->filter()->toArray();

            // Para preguntas sobre jugadores, usar opciones genéricas ya que no tenemos acceso al FootballDataService
            // T46: no aplica si la plantilla ya tiene opciones Sí/No ("¿Algún jugador marcará doblete?").
            $hasYesNoOptions = collect($options)->contains(fn ($option) => in_array(mb_strtolower(trim($option['text'])), ['sí', 'si'], true));
            if (strpos($questionText, 'jugador') !== false && !$hasYesNoOptions) {
                $options = [
                    ['text' => 'Jugador Local 1', 'is_correct' => false],
                    ['text' => 'Jugador Local 2', 'is_correct' => false],
                    ['text' => 'Jugador Visitante 1', 'is_correct' => false],
                    ['text' => 'Jugador Visitante 2', 'is_correct' => false]
                ];
                shuffle($options);
            }

            $availableUntil = \Carbon\Carbon::parse($match->date)
                ->setTimezone('UTC')
                ->format('Y-m-d H:i:s');

            $questionData = [
                'type' => $template->type,
                'title' => $questionText,
                'description' => $questionText,
                'competition_id' => $match->competition_id,
                'group_id' => $group->id,
                'match_id' => $match->id,
                'available_until' => $availableUntil,
                'points' => $template->type === 'predictive' ? ($match->is_featured ? 600 : 300) : 0,
                'is_featured' => $match->getQuestionFeaturedValue(),
                'options' => $options,
                'template_question_id' => $template->id ?? null,
            ];

            if (!isset($questionData['title']) || !isset($questionData['options'])) {
                Log::warning('Datos de pregunta incompletos:', [
                    'question_data' => $questionData,
                    'match_id' => $match->id
                ]);
                return null;
            }

            $question = Question::firstOrCreate([
                'match_id' => $questionData['match_id'],
                'group_id' => $questionData['group_id'],
                'template_question_id' => $questionData['template_question_id']
            ], [
                'type' => $template->type,
                'title' => $questionData['title'],
                'description' => $questionData['description'],
                'competition_id' => $questionData['competition_id'],
                'group_id' => $questionData['group_id'],
                'match_id' => $questionData['match_id'],
                'available_until' => $availableUntil,
                'points' => $template->type === 'predictive' ? ($match->is_featured ? 600 : 300) : 0,
                'is_featured' => $match->getQuestionFeaturedValue(),
                'template_question_id' => $questionData['template_question_id']
            ]);

            if ($template->type === 'predictive' && is_array($questionData['options'])) {
                foreach ($questionData['options'] as $option) {
                    QuestionOption::updateOrCreate(
                        [
                            'question_id' => $question->id,
                            'text' => $option['text']
                        ],
                        [
                            'is_correct' => $option['is_correct'] ?? false
                        ]
                    );
                }
            }

            if ($template->type === 'social') {
                $members = $group->users;
                foreach ($members as $member) {
                    QuestionOption::updateOrCreate(
                        [
                            'question_id' => $question->id,
                            'text' => $member->name
                        ],
                        [
                            'is_correct' => false
                        ]
                    );
                }
            }

            Log::info('Pregunta creada:', [
                'question_id' => $question->id,
                'match_id' => $match->id,
                'title' => $questionText
            ]);

            return $question->load('options');
        } catch (\Exception $e) {
            Log::error('Error al crear pregunta desde template:', [
                'error' => $e->getMessage(),
                'match_id' => $match->id
            ]);
            return null;
        }
    }
}
