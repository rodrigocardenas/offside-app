<?php

namespace App\Http\Controllers;

use App\Exceptions\GroupAccessException;
use App\Models\Answer;
use App\Models\Competition;
use App\Models\FootballMatch;
use App\Models\Group;
use App\Models\GroupPenalty;
use App\Models\PreMatch;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\TemplateQuestion;
use App\Models\User;
use App\Notifications\NewPredictiveQuestionsAvailable;
use App\Services\FootballDataService;
use App\Services\FootballService;
use App\Services\GroupPreMatchDetailService;
use App\Services\GroupPreMatchesService;
use App\Services\GroupRankingPreviewService;
use App\Services\GroupRoleService;
use App\Services\OnboardingStateService;
use App\Services\OpenAIService;
use App\Traits\HandlesQuestions;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

class GroupController extends Controller
{
    use HandlesQuestions;

    protected $footballDataService;

    protected $openAIService;

    protected $groupRoleService;

    protected $competitionMapping = [
        'champions' => 2001,  // UEFA Champions League
        'laliga' => 2014,    // La Liga
        'premier' => 2021,   // Premier League
        'world-club-championship' => 15,
        'liga-colombia' => 121,
        'chile-campeonato-nacional' => 127,
    ];

    protected $questionTemplates = [
        [
            'template' => '¿Qué equipo anotará el primer gol en el partido {home} vs {away}?',
            'options' => [
                '{home}',
                '{away}',
                'Ningún equipo (0-0)',
            ],
        ],
        [
            'template' => '¿Habrá más de 2.5 goles en el partido {home} vs {away}?',
            'options' => [
                'Sí',
                'No',
            ],
        ],
        [
            'template' => '¿Habrá alguna tarjeta roja en el partido {home} vs {away}?',
            'options' => [
                'Sí',
                'No',
            ],
        ],
        [
            'template' => '¿Cuál será el resultado del partido {home} vs {away}?',
            'options' => [
                'Victoria {home}',
                'Empate',
                'Victoria {away}',
            ],
        ],
        [
            'template' => '¿En qué mitad se anotarán más goles en el partido {home} vs {away}?',
            'options' => [
                'Primera mitad',
                'Segunda mitad',
                'Igual cantidad en ambas',
            ],
        ],
    ];

    public function __construct(
        FootballDataService $footballDataService,
        OpenAIService $openAIService,
        GroupRoleService $groupRoleService
    ) {
        $this->footballDataService = $footballDataService;
        $this->openAIService = $openAIService;
        $this->groupRoleService = $groupRoleService;
    }

    public function index()
    {
        $user = auth()->user();

        $groups = $user->groups()
            ->with([
                'creator:id,name',
                'competition:id,name,type,crest_url',
                'users' => function ($query) {
                    $query->select('users.id', 'users.name')
                        ->with('roles:id,name');
                },
            ])
            ->withCount('users')
            ->get();

        // Enrich groups with additional data
        $groups = $groups->map(function ($group) use ($user) {
            $group->userRank = $group->getUserRank($user->id);
            $group->pending = $group->hasPendingPredictions($user->id);

            return $group;
        });

        $officialGroups = $groups->where('category', 'official');
        $amateurGroups = $groups->where('category', 'amateur');

        // Calculate user stats
        $userStreak = $this->calculateUserStreak($user);
        $userAccuracy = $this->calculateUserAccuracy($user);
        $totalGroups = $groups->count();

        // Get featured public group and featured match
        $featuredGroup = $this->getFeaturedPublicGroup();
        $featuredQuizGroup = $this->getFeaturedQuizGroup();
        $featuredMatch = $this->getFeaturedMatch($groups);

        // C6: un grupo publico activo por competicion (champions -> laliga -> premier).
        $featuredGroups = $this->getFeaturedCompetitionGroups();
        $featuredGroupMemberIds = $featuredGroups->isEmpty()
            ? []
            : DB::table('group_user')
                ->where('user_id', $user->id)
                ->whereIn('group_id', $featuredGroups->pluck('id'))
                ->pluck('group_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

        // Check for pending predictions
        $hasPendingPredictions = $this->checkPendingPredictions($user, $groups);

        $onboarding = app(OnboardingStateService::class)->forUser($user, $groups, $featuredGroup);

        return view('groups.index', compact(
            'onboarding',
            'officialGroups',
            'amateurGroups',
            'userStreak',
            'userAccuracy',
            'totalGroups',
            'featuredGroup',
            'featuredQuizGroup',
            'featuredMatch',
            'hasPendingPredictions',
            'featuredGroups',
            'featuredGroupMemberIds'
        ));
    }

    public function create()
    {
        $competitions = Competition::whereIn('type', [
            'laliga',
            'premier',
            'champions',
        ])->get();

        $isAdmin = (bool) auth()->user()->is_admin;

        return view('groups.create', compact('competitions', 'isAdmin'));
    }

    public function store(Request $request)
    {
        $onboardingInvite = $request->input('onboarding_flow') === 'invite';

        // Verificar si ya existe un grupo con el mismo nombre creado por el mismo usuario en los últimos 5 segundos
        $recentGroup = Group::where('name', $request->name)
            ->where('created_by', auth()->id())
            ->where('created_at', '>=', now()->subSeconds(5))
            ->first();

        if ($recentGroup) {
            if ($onboardingInvite) {
                $this->setOnboardingStep(5);
            }

            return redirect()->route('groups.show', $recentGroup)
                ->with('success', __('controllers.groups.created_successfully'))
                ->with('open_invite_modal', $onboardingInvite);
        }

        // Un usuario no admin solo crea grupos 'official': se ignora la categoria enviada
        // (incluida 'amateur' o vacia) para no romper formularios antiguos. Pedir public/quiz
        // sigue siendo un intento explicito de escalar y recibe 403 mas abajo.
        $isAppAdmin = (bool) auth()->user()->is_admin;
        if (! $isAppAdmin && ! in_array($request->input('category'), ['public', 'quiz'], true)) {
            $request->merge(['category' => 'official']);
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'competition_id' => 'nullable|exists:competitions,id',
            'category' => 'required|in:official,amateur,public,quiz',
            'expires_at' => [
                'required_if:category,public,quiz',
                'nullable',
                'date_format:Y-m-d\TH:i',
                'after:now',
            ],
        ]);

        // Validación de seguridad: solo admins pueden crear grupos públicos y quiz
        if (($request->category === 'public' || $request->category === 'quiz') && ! $isAppAdmin) {
            abort(403, 'Solo administradores pueden crear este tipo de grupos');
        }

        // Usar una transacción para asegurar la atomicidad
        return DB::transaction(function () use ($request, $onboardingInvite) {
            // Verificar si ya existe un grupo idéntico
            $existingGroup = Group::where('name', $request->name)
                ->where('created_by', auth()->id())
                ->where('competition_id', $request->competition_id)
                ->where('category', $request->category)
                ->first();

            if ($existingGroup) {
                if ($onboardingInvite) {
                    $this->setOnboardingStep(5);
                }

                return redirect()->route('groups.show', $existingGroup)
                    ->with('success', __('controllers.groups.created_successfully'))
                    ->with('open_invite_modal', $onboardingInvite);
            }

            // Generar un código único
            do {
                $code = Str::random(6);
            } while (Group::where('code', $code)->exists());

            $group = Group::create([
                'name' => $request->name,
                'code' => $code,
                'created_by' => auth()->id(),
                'competition_id' => $request->competition_id,
                'category' => $request->category,
                'reward_or_penalty' => $request->reward_or_penalty,
                'expires_at' => ($request->category === 'public' || $request->category === 'quiz') ? $request->expires_at : null,
            ]);

            if (! $group->users()->where('user_id', auth()->id())->exists()) {
                $group->users()->attach(auth()->id());
            }

            // Limpiar cualquier caché relacionada
            Cache::forget('user_'.auth()->id().'_groups');
            Cache::forget('groups_list');

            if ($onboardingInvite) {
                $this->setOnboardingStep(5);
            }

            return redirect()->route('groups.show', $group)
                ->with('success', __('controllers.groups.created_successfully'))
                ->with('open_invite_modal', $onboardingInvite);
        });
    }

    /**
     * Persist the onboarding wizard step of the authenticated user (contract C1).
     */
    private function setOnboardingStep(int $step): void
    {
        $user = auth()->user();
        $user->onboarding_step = $step;
        $user->save();
    }

    protected function createPredictiveQuestion(Group $group)
    {
        try {
            $matches = FootballMatch::where('status', 'Not Started')
                ->where('date', '>=', now())
                ->where('date', '<=', now()->addDays(5))
                ->orderBy('is_featured', 'desc')
                ->orderBy('date')
                ->limit(5)
                ->get();

            if ($matches->isEmpty()) {
                Log::warning('No se encontraron partidos próximos en el calendario');

                return collect();
            }

            $matchesData = collect($matches)->map(function ($match) {
                if (! isset($match['id']) || ! isset($match['home_team']) || ! isset($match['away_team'])) {
                    Log::warning('Partido con datos incompletos:', ['match' => $match]);

                    return null;
                }

                return [
                    'id' => $match['id'],
                    'home_team' => is_array($match['home_team']) ? $match['home_team']['name'] : $match['home_team'],
                    'away_team' => is_array($match['away_team']) ? $match['away_team']['name'] : $match['away_team'],
                    'date' => $match['date'] ?? now(),
                    'competition' => $match['competition_id'] ?? null,
                ];
            })->filter()->values()->toArray();

            if (empty($matchesData)) {
                Log::warning('No hay partidos válidos después de la validación');

                return collect();
            }

            $questions = $this->generateQuestionsForMatches($matchesData, $group);

            // Enviar notificación de nuevas preguntas si se generaron
            if ($questions->count() > 0) {
                // Obtener IDs de usuarios ya notificados para evitar N+1 queries
                $notifiedUserIds = DB::table('notifications')
                    ->where('type', NewPredictiveQuestionsAvailable::class)
                    ->where('read_at', null)
                    ->whereRaw("JSON_EXTRACT(data, '$.group_id') = ?", [$group->id])
                    ->pluck('notifiable_id')
                    ->unique();

                // Notificar solo a usuarios no notificados
                $usersToNotify = $group->users->whereNotIn('id', $notifiedUserIds);

                foreach ($usersToNotify as $user) {
                    $user->notify(new NewPredictiveQuestionsAvailable($group, $questions->count()));
                }
            }

            return $questions;
        } catch (\Exception $e) {
            Log::error('Error al crear pregunta predictiva:', [
                'error' => $e->getMessage(),
                'group_id' => $group->id,
            ]);

            return collect();
        }
    }

    public function show(Group $group, FootballService $service)
    {
        // 🎮 Regenerar sesión para quiz groups para asegurar token CSRF válido
        if ($group->category === 'quiz') {
            Session::regenerate();

            return $this->showGroupData($group);
        }

        // Cache key para el grupo
        $cacheKey = "group_{$group->id}_show_data";

        // Intentar obtener datos del caché
        $cachedData = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($group) {
            // Obtener roles
            $roles = $this->groupRoleService->getGroupRoles($group);

            // Cargar relaciones del grupo de manera optimizada
            $group->load([
                'competition:id,name,type,crest_url',
                'users' => function ($query) use ($group) {
                    // Phase 4 Optimization: Use cached group_user.points instead of recalculating SUM(answers.points_earned)
                    $query->select('users.id', 'users.name', 'users.avatar')
                        ->selectRaw('group_user.points as total_points')
                        ->with([
                            'answers' => function ($query) use ($group) {
                                $query->select('answers.id', 'answers.user_id', 'answers.points_earned', 'answers.question_id')
                                    ->whereHas('question', function ($questionQuery) use ($group) {
                                        $questionQuery->where('group_id', $group->id);
                                    });
                            },
                        ]);
                },
                'chatMessages' => function ($query) {
                    $query->select('chat_messages.id', 'chat_messages.message', 'chat_messages.user_id', 'chat_messages.group_id', 'chat_messages.created_at')
                        ->with('user:id,name,avatar')
                        ->latest()
                        ->limit(50); // Limitar mensajes de chat para mejor rendimiento
                },
            ]);

            // Asignar roles
            $this->groupRoleService->assignRolesToUsers($group, $roles);

            // Obtener preguntas y respuestas
            $matchQuestions = $this->getMatchQuestions($group, $roles);
            // dd($matchQuestions);
            $socialQuestion = $this->getSocialQuestion($group, $roles);
            $quizQuestions = $this->getQuizQuestions($group);  // 🎮 Obtener preguntas quiz
            $userAnswers = $this->getUserAnswers($group, $matchQuestions, $socialQuestion);

            // Phase 4 Optimization: Prepare top 3 users from database, avoiding in-memory sorting
            $topUsers = $group->rankedUsers()->limit(3)->get();

            return [
                'group' => $group,
                'matchQuestions' => $matchQuestions,
                'quizQuestions' => $quizQuestions,  // 🎮 Pasar preguntas quiz
                'userAnswers' => $userAnswers,
                'socialQuestion' => $socialQuestion,
                'topUsers' => $topUsers,  // Pre-sorted top 3 users
            ];
        });

        if (! $cachedData['group']->users->contains('id', auth()->id())) {
            // si es el grupo oficial de la app (config groups.auto_join_group_id; null lo desactiva)
            // O es un grupo de quiz (categoría 'quiz'): AGREGAR al usuario al grupo automáticamente
            $autoJoinGroupId = config('groups.auto_join_group_id');
            if (($autoJoinGroupId !== null && $group->id === (int) $autoJoinGroupId) || $group->category === 'quiz') {
                $group->users()->attach(auth()->id());
                // Limpiar caché relacionada
                Cache::forget('user_'.auth()->id().'_groups');
                Cache::forget('groups_list');
                // La lista de miembros cacheada ya no vale: sin esto, la siguiente visita
                // no veria al nuevo miembro e intentaria unirlo otra vez.
                Cache::forget($cacheKey);
                // Recargar datos frescos
                $group->load([
                    'competition:id,name,type,crest_url',
                    'users' => function ($query) use ($group) {
                        // Phase 4 Optimization: Use cached group_user.points instead of recalculating SUM(answers.points_earned)
                        $query->select('users.id', 'users.name', 'users.avatar')
                            ->selectRaw('group_user.points as total_points')
                            ->with([
                                'answers' => function ($query) use ($group) {
                                    $query->select('answers.id', 'answers.user_id', 'answers.points_earned', 'answers.question_id')
                                        ->whereHas('question', function ($questionQuery) use ($group) {
                                            $questionQuery->where('group_id', $group->id);
                                        });
                                },
                            ]);
                    },
                    'chatMessages' => function ($query) {
                        $query->select('chat_messages.id', 'chat_messages.message', 'chat_messages.user_id', 'chat_messages.group_id', 'chat_messages.created_at')
                            ->with('user:id,name,avatar')
                            ->latest()
                            ->limit(50);
                    },
                ]);

                $this->groupRoleService->assignRolesToUsers($group, $this->groupRoleService->getGroupRoles($group));

                $matchQuestions = $this->getMatchQuestions($group, $this->groupRoleService->getGroupRoles($group));
                $socialQuestion = $this->getSocialQuestion($group, $this->groupRoleService->getGroupRoles($group));
                $quizQuestions = $this->getQuizQuestions($group);  // 🎮 Obtener preguntas quiz
                $userAnswers = $this->getUserAnswers($group, $matchQuestions, $socialQuestion);

                // Phase 4 Optimization: Prepare top 3 users from database
                $topUsers = $group->rankedUsers()->limit(3)->get();

                return view('groups.show', array_merge([
                    'group' => $group,
                    'matchQuestions' => $matchQuestions,
                    'quizQuestions' => $quizQuestions,  // 🎮 Pasar preguntas quiz
                    'userAnswers' => $userAnswers,
                    'socialQuestion' => $socialQuestion,
                    'topUsers' => $topUsers,  // Pre-sorted top 3 users
                    'currentMatchday' => null,
                ], $this->rankingPreviewData($group), $this->myGroupPointsData($group)))->with('success', __('controllers.groups.joined_official_successfully'));
            }
            throw new GroupAccessException(
                'No tienes acceso a este grupo',
                $group->id,
                auth()->id()
            );
        }

        // C3: per-user ranking data, computed outside the shared group cache.
        return view('groups.show', array_merge(
            $cachedData,
            ['currentMatchday' => null],
            $this->rankingPreviewData($group),
            $this->myGroupPointsData($group)
        ));
    }

    /**
     * Compact ranking for groups.show (contract C3): rankingPreview, myRank, membersCount.
     * Never cached with the group data, so is_me/myRank belong to the current user.
     */
    private function rankingPreviewData(Group $group): array
    {
        return app(GroupRankingPreviewService::class)->forUser($group, auth()->id());
    }

    /**
     * Construir datos del grupo sin caché (para grupos de quiz)
     */
    protected function showGroupData(Group $group)
    {
        // Auto-agregar usuario a grupo de quiz
        if (! $group->users->contains('id', auth()->id())) {
            $group->users()->attach(auth()->id());
            Cache::forget('user_'.auth()->id().'_groups');
            Cache::forget('groups_list');
        }

        // Obtener roles
        $roles = $this->groupRoleService->getGroupRoles($group);

        // Cargar relaciones del grupo
        $group->load([
            'competition:id,name,type,crest_url',
            'users' => function ($query) use ($group) {
                // Phase 4 Optimization: Use cached group_user.points instead of recalculating SUM(answers.points_earned)
                $query->select('users.id', 'users.name', 'users.avatar')
                    ->selectRaw('group_user.points as total_points')
                    ->with([
                        'answers' => function ($query) use ($group) {
                            $query->select('answers.id', 'answers.user_id', 'answers.points_earned', 'answers.question_id')
                                ->whereHas('question', function ($questionQuery) use ($group) {
                                    $questionQuery->where('group_id', $group->id);
                                });
                        },
                    ]);
            },
            'chatMessages' => function ($query) {
                $query->select('chat_messages.id', 'chat_messages.message', 'chat_messages.user_id', 'chat_messages.group_id', 'chat_messages.created_at')
                    ->with('user:id,name,avatar')
                    ->latest()
                    ->limit(50);
            },
        ]);

        // Asignar roles
        $this->groupRoleService->assignRolesToUsers($group, $roles);

        // Obtener preguntas y respuestas
        $matchQuestions = $this->getMatchQuestions($group, $roles);
        $socialQuestion = $this->getSocialQuestion($group, $roles);
        $quizQuestions = $this->getQuizQuestions($group);  // 🎮 Obtener preguntas quiz
        $userAnswers = $this->getUserAnswers($group, $matchQuestions, $socialQuestion);

        // Phase 4 Optimization: Prepare top 3 users from database
        $topUsers = $group->rankedUsers()->limit(3)->get();

        return view('groups.show', array_merge([
            'group' => $group,
            'matchQuestions' => $matchQuestions,
            'quizQuestions' => $quizQuestions,  // 🎮 Pasar preguntas quiz
            'userAnswers' => $userAnswers,
            'socialQuestion' => $socialQuestion,
            'topUsers' => $topUsers,  // Pre-sorted top 3 users
            'currentMatchday' => null,
        ], $this->rankingPreviewData($group), $this->myGroupPointsData($group)));
    }

    protected function generateMatchQuestions($matches, $group)
    {
        Log::info('Generando preguntas para partidos:', [
            'competition' => $group->competition->type,
            'total_matches' => count($matches),
        ]);

        $questions = collect();

        foreach ($matches as $match) {
            $availableUntil = null;
            try {
                if (isset($match['date']) && $match['date'] !== 'Fecha del partido') {
                    $availableUntil = Carbon::parse($match['date']);
                } else {
                    $availableUntil = now()->addDay();
                }
            } catch (\Exception $e) {
                Log::warning('Error al parsear fecha del partido, usando fecha por defecto', [
                    'date' => $match['date'],
                    'error' => $e->getMessage(),
                ]);
                $availableUntil = now()->addDay();
            }

            $questionData = [
                'title' => $this->generateQuestionText($match),
                'description' => $this->generateQuestionText($match),
                'type' => 'predictive',
                'points' => 300,
                'group_id' => $group->id,
                'match_id' => $match['id'],
                'available_until' => $availableUntil,
            ];

            $question = Question::create([
                'title' => $questionData['title'],
                'description' => $questionData['description'],
                'type' => 'predictive',
                'points' => $questionData['points'],
                'group_id' => $questionData['group_id'],
                'match_id' => $questionData['match_id'],
                'available_until' => $questionData['available_until'],
                'is_featured' => $match->getQuestionFeaturedValue(),
            ]);

            foreach ($this->generateOptions($match) as $option) {
                QuestionOption::updateOrCreate(
                    [
                        'question_id' => $question->id,
                        'text' => $option['text'],
                    ],
                    [
                        'is_correct' => $option['is_correct'] ?? false,
                    ]
                );
            }

            $questions->push($question->load('options'));
        }

        return $questions;
    }

    protected function generateQuestionText($match)
    {
        $template = $this->questionTemplates[rand(0, count($this->questionTemplates) - 1)];

        return str_replace(
            ['{{home_team}}', '{{away_team}}', '{{ home_team }}', '{{ away_team }}'],
            [$match['home_team'], $match['away_team'], $match['home_team'], $match['away_team']],
            $template['template']
        );
    }

    protected function generateOptions($match)
    {
        $template = $this->questionTemplates[rand(0, count($this->questionTemplates) - 1)];

        return collect($template['options'])->map(function ($option) use ($match) {
            return [
                'text' => str_replace(
                    ['{{home_team}}', '{{away_team}}', '{{ home_team }}', '{{ away_team }}'],
                    [$match['home_team'], $match['away_team'], $match['home_team'], $match['away_team']],
                    $option
                ),
                'is_correct' => $option === $match['home_team'] || $option === $match['away_team'],
            ];
        })->toArray();
    }

    /**
     * Show the form for editing the group.
     */
    public function edit(Group $group)
    {
        // Solo el creador del grupo puede editar
        $this->authorize('update', $group);

        $competitions = Competition::whereIn('type', [
            'laliga',
            'premier',
            'champions',
        ])->get();

        $members = $group->users()->get();

        return view('groups.edit', compact('group', 'competitions', 'members'));
    }

    /**
     * Update the group information.
     */
    public function update(Request $request, Group $group)
    {
        // Solo el creador del grupo puede editar
        $this->authorize('update', $group);

        Log::info('GroupController::update iniciado para grupo: '.$group->id);
        Log::info('Request files:', ['files' => array_keys($request->allFiles()), 'has_cover_image' => $request->hasFile('cover_image')]);
        Log::info('Config cloudflare:', ['enabled' => config('cloudflare.enabled')]);

        $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'cover_image' => 'nullable|image|mimes:jpeg,png,webp,gif,avif|max:5120',
        ]);

        $data = $request->only(['name']);

        // Procesar imagen de portada si se subió
        if ($request->hasFile('cover_image')) {
            Log::info('✅ Imagen de portada detectada en request, procesando...');
            try {
                $file = $request->file('cover_image');
                Log::info('Archivo recibido:', ['name' => $file->getClientOriginalName(), 'size' => $file->getSize(), 'mime' => $file->getMimeType()]);

                // Intentar subir a Cloudflare si está habilitado
                if (config('cloudflare.enabled')) {
                    try {
                        // Eliminar imagen anterior de Cloudflare si existe
                        if ($group->cover_provider === 'cloudflare' && $group->cover_cloudflare_id) {
                            try {
                                CloudflareImages::delete($group->cover_cloudflare_id);
                                Log::info('Imagen de portada anterior de Cloudflare eliminada: '.$group->cover_cloudflare_id);
                            } catch (\Exception $e) {
                                Log::warning('Error eliminando imagen anterior de Cloudflare: '.$e->getMessage());
                            }
                        }

                        // Subir nueva imagen a Cloudflare
                        $cloudflareId = CloudflareImages::upload(
                            $file,
                            'group_cover_'.$group->id
                        );

                        if ($cloudflareId) {
                            $data['cover_cloudflare_id'] = $cloudflareId;
                            $data['cover_provider'] = 'cloudflare';

                            Log::info('Imagen de portada subida a Cloudflare exitosamente', [
                                'cloudflare_id' => $cloudflareId,
                                'group_id' => $group->id,
                            ]);
                        } else {
                            throw new Exception('Invalid Cloudflare response');
                        }
                    } catch (\Exception $e) {
                        Log::warning('Error subiendo a Cloudflare, usando almacenamiento local: '.$e->getMessage());
                        // Fallback a storage local
                        $this->storeCoverImageLocally($file, $group, $data);
                    }
                } else {
                    // Cloudflare deshabilitado, usar storage local
                    Log::info('📁 Cloudflare deshabilitado, guardando localmente...');
                    $this->storeCoverImageLocally($file, $group, $data);
                }

            } catch (\Exception $e) {
                Log::error('Error procesando imagen de portada: '.$e->getMessage(), [
                    'exception' => $e,
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);

                return redirect()->route('groups.edit', $group)
                    ->withErrors(['cover_image' => 'Error al procesar la imagen. Por favor intenta de nuevo.']);
            }
        } else {
            Log::info('❌ NO se detectó archivo cover_image en el request');
        }

        Log::info('Datos a actualizar:', $data);
        $group->update($data);
        Log::info('Grupo actualizado exitosamente');

        return redirect()->route('groups.show', $group)
            ->with('status', 'group-updated');
    }

    /**
     * Store cover image in local storage.
     * Helper method for fallback storage.
     */
    private function storeCoverImageLocally($file, $group, &$data): void
    {
        $filename = 'cover_'.$group->id.'_'.time().'.'.$file->extension();

        // Guardar en storage/app/public/covers
        $path = $file->storeAs('covers', $filename, 'public');
        Log::info('Imagen de portada guardada localmente en: '.$path);

        // Guardar el nombre del archivo en la BD
        $data['cover_image'] = $filename;
        $data['cover_provider'] = 'local';
        unset($data['cover_cloudflare_id']);

        // Eliminar imagen anterior de Cloudflare si existe
        if ($group->cover_provider === 'cloudflare' && $group->cover_cloudflare_id) {
            try {
                CloudflareImages::delete($group->cover_cloudflare_id);
                Log::info('Imagen anterior de Cloudflare eliminada al cambiar a local: '.$group->cover_cloudflare_id);
            } catch (\Exception $e) {
                Log::warning('Error eliminando imagen anterior de Cloudflare: '.$e->getMessage());
            }
        }
    }

    public function join(Request $request)
    {
        $request->validate([
            'code' => 'required|string|max:10',
        ]);

        Log::info('Solicitud de unirse a grupo', [
            'code' => $request->code,
            'user_id' => auth()->id(),
            'user_agent' => request()->userAgent(),
            'ip' => request()->ip(),
        ]);

        // Buscar el grupo por código
        $group = Group::where('code', $request->code)->first();

        if (! $group) {
            Log::warning('Intento de unirse a grupo inexistente', [
                'code' => $request->code,
                'user_id' => auth()->id(),
            ]);

            return redirect()->route('groups.index')
                ->with('error', __('controllers.groups.invalid_code'));
        }

        return DB::transaction(function () use ($request, $group) {

            // Verificar si ya es miembro usando la relación pivot con bloqueo
            $existingMembership = $group->users()
                ->where('user_id', auth()->id())
                ->lockForUpdate()
                ->first();

            if ($existingMembership) {
                Log::info('Usuario ya es miembro del grupo', [
                    'user_id' => auth()->id(),
                    'group_id' => $group->id,
                    'code' => $request->code,
                ]);

                if ($request->boolean('onboarding_continue')) {
                    return $this->continueOnboardingAfterJoin();
                }

                return redirect()->route('groups.show', $group)
                    ->with('error', __('controllers.groups.already_member'));
            }

            if ($group->isExpired()) {
                return $this->rejectExpiredGroupJoin($group, $request->code);
            }

            // Verificar si hay una solicitud reciente del mismo usuario para el mismo grupo
            $recentJoin = DB::table('group_user')
                ->where('user_id', auth()->id())
                ->where('group_id', $group->id)
                ->where('created_at', '>=', now()->subSeconds(5))
                ->first();

            if ($recentJoin) {
                Log::info('Solicitud reciente detectada, evitando duplicado', [
                    'user_id' => auth()->id(),
                    'group_id' => $group->id,
                    'code' => $request->code,
                ]);

                if ($request->boolean('onboarding_continue')) {
                    return $this->continueOnboardingAfterJoin();
                }

                return redirect()->route('groups.show', $group)
                    ->with('success', __('controllers.groups.joined_successfully'));
            }

            // Agregar usuario al grupo
            $group->users()->attach(auth()->id(), [
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            Log::info('Usuario agregado exitosamente al grupo', [
                'user_id' => auth()->id(),
                'group_id' => $group->id,
                'code' => $request->code,
            ]);

            // Limpiar caché relacionada (incluida la vista del grupo: su lista de miembros decide el acceso)
            Cache::forget('user_'.auth()->id().'_groups');
            Cache::forget('groups_list');
            Cache::forget("group_{$group->id}_show_data");

            if ($request->boolean('onboarding_continue')) {
                return $this->continueOnboardingAfterJoin();
            }

            return redirect()->route('groups.show', $group)
                ->with('success', __('controllers.groups.joined_successfully'));
        });
    }

    public function leave(Group $group)
    {
        // Verificar que el usuario sea miembro del grupo
        if (! $group->users()->where('user_id', auth()->id())->exists()) {
            return redirect()->route('groups.index')
                ->with('error', __('controllers.groups.not_member'));
        }

        // Remover solo al usuario actual
        $group->users()->detach(auth()->id());
        Cache::forget("group_{$group->id}_show_data");

        return redirect()->route('groups.index')
            ->with('success', __('controllers.groups.left_successfully'));
    }

    public function removeMember(Group $group, User $user)
    {
        $this->authorize('update', $group);

        // No puede eliminarse a sí mismo, use leave para eso
        if ($user->id === auth()->id()) {
            return redirect()->route('groups.edit', $group)
                ->with('error', __('Para salir del grupo usa la opción "Salir del grupo".'));
        }

        // Verificar que el usuario sea miembro del grupo
        if (! $group->users()->where('user_id', $user->id)->exists()) {
            return redirect()->route('groups.edit', $group)
                ->with('error', __('El usuario no pertenece a este grupo.'));
        }

        $group->users()->detach($user->id);
        // Sin esto el expulsado seguiria viendo el grupo hasta 5 min (show usa la lista cacheada).
        Cache::forget("group_{$group->id}_show_data");

        return redirect()->route('groups.edit', $group)
            ->with('status', 'member-removed');
    }

    public function toggleAdmin(Group $group, User $user)
    {
        $this->authorize('update', $group);

        // No puede modificarse a sí mismo
        if ($user->id === auth()->id()) {
            return redirect()->route('groups.edit', $group)
                ->with('error', __('No puedes modificar tu propio rol.'));
        }

        // Verificar que sea miembro
        $membership = $group->users()->where('user_id', $user->id)->first();
        if (! $membership) {
            return redirect()->route('groups.edit', $group)
                ->with('error', __('El usuario no pertenece a este grupo.'));
        }

        $isAdmin = (bool) $membership->pivot->is_admin;
        $group->users()->updateExistingPivot($user->id, ['is_admin' => ! $isAdmin]);
        Cache::forget("group_{$group->id}_show_data");

        return redirect()->route('groups.edit', $group)
            ->with('status', $isAdmin ? 'admin-removed' : 'admin-assigned');
    }

    /**
     * Onboarding join flow: move the wizard to step 4 and go back home (contract C1).
     */
    private function continueOnboardingAfterJoin()
    {
        $this->setOnboardingStep(4);

        return redirect()->route('home');
    }

    /**
     * Expired groups do not accept new members (existing members keep access).
     */
    private function rejectExpiredGroupJoin(Group $group, string $code)
    {
        Log::info('Intento de unirse a grupo expirado', [
            'user_id' => auth()->id(),
            'group_id' => $group->id,
            'code' => $code,
        ]);

        return redirect()->route('groups.index')
            ->with('error', __('controllers.groups.group_expired'));
    }

    /**
     * GET /invite/{code} and /groups/invite/{code}: only show the confirmation
     * screen. Never creates a membership (contract C2).
     */
    public function showInvite($code)
    {
        $group = Group::where('code', $code)
            ->with(['creator', 'competition'])
            ->withCount('users')
            ->first();

        if (! $group) {
            Log::warning('Invitación con código inexistente', [
                'code' => $code,
                'user_id' => auth()->id(),
            ]);

            return redirect()->route('groups.index')
                ->with('error', __('controllers.groups.invalid_invitation'));
        }

        return view('groups.invite-confirm', [
            'group' => $group,
            'code' => $code,
            'isMember' => $group->users()->where('user_id', auth()->id())->exists(),
            'isExpired' => $group->isExpired(),
            'coverUrl' => $group->coverBackgroundUrl(),
        ]);
    }

    /**
     * POST /invite/{code} (invite.accept): join the group after confirmation.
     */
    public function acceptInvite($code)
    {
        Log::info('Solicitud de unirse a grupo por invitación', [
            'code' => $code,
            'user_id' => auth()->id(),
            'user_agent' => request()->userAgent(),
            'ip' => request()->ip(),
        ]);

        // Buscar el grupo por código
        $group = Group::where('code', $code)->first();

        if (! $group) {
            Log::warning('Intento de unirse a grupo inexistente por invitación', [
                'code' => $code,
                'user_id' => auth()->id(),
            ]);

            return redirect()->route('groups.index')
                ->with('error', __('controllers.groups.invalid_invitation'));
        }

        return DB::transaction(function () use ($code, $group) {

            // Verificar si ya es miembro usando la relación pivot con bloqueo
            $existingMembership = $group->users()
                ->where('user_id', auth()->id())
                ->lockForUpdate()
                ->first();

            if ($existingMembership) {
                Log::info('Usuario ya es miembro del grupo', [
                    'user_id' => auth()->id(),
                    'group_id' => $group->id,
                    'code' => $code,
                ]);

                return redirect()->route('groups.show', $group)
                    ->with('info', __('controllers.groups.already_member'));
            }

            if ($group->isExpired()) {
                return $this->rejectExpiredGroupJoin($group, $code);
            }

            // Verificar si hay una solicitud reciente del mismo usuario para el mismo grupo
            $recentJoin = DB::table('group_user')
                ->where('user_id', auth()->id())
                ->where('group_id', $group->id)
                ->where('created_at', '>=', now()->subSeconds(5))
                ->first();

            if ($recentJoin) {
                Log::info('Solicitud reciente detectada, evitando duplicado', [
                    'user_id' => auth()->id(),
                    'group_id' => $group->id,
                    'code' => $code,
                ]);

                return redirect()->route('groups.show', $group)
                    ->with('success', __('controllers.groups.joined_successfully'));
            }

            // Agregar usuario al grupo
            $group->users()->attach(auth()->id(), [
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            Log::info('Usuario agregado exitosamente al grupo', [
                'user_id' => auth()->id(),
                'group_id' => $group->id,
                'code' => $code,
            ]);

            $this->markInviteOnboarding();

            // Limpiar caché relacionada
            Cache::forget('user_'.auth()->id().'_groups');
            Cache::forget('groups_list');
            Cache::forget("group_{$group->id}_show_data");

            return redirect()->route('groups.show', $group)
                ->with('success', __('controllers.groups.joined_successfully'));
        });
    }

    /**
     * Contract C1.2: a new member who joined through an invitation and still has the
     * onboarding pending gets the short (invite) onboarding.
     */
    private function markInviteOnboarding(): void
    {
        $user = auth()->user();

        if ($user->onboarding_completed_at !== null
            || $user->onboarding_dismissed_at !== null
            || $user->onboarding_source !== null) {
            return;
        }

        $user->onboarding_source = 'invite';
        $user->save();
    }

    protected function getNextMatchdayMatches($competition)
    {
        $apiCompetitionId = $this->competitionMapping[$competition->type] ?? null;

        if (! $apiCompetitionId) {
            return collect();
        }

        try {
            $matches = $this->footballDataService->getNextMatchesByCompetition($apiCompetitionId);

            return collect($matches)->map(function ($match) {
                return [
                    'id' => $match->id ?? null,
                    'home_team' => $match->home_team->name ?? '',
                    'away_team' => $match->away_team->name ?? '',
                    'date' => $match->utcDate ?? now(),
                ];
            });
        } catch (\Exception $e) {
            Log::error('Error al obtener partidos de la próxima jornada: '.$e->getMessage());

            return collect();
        }
    }

    protected function createSocialQuestion(Group $group)
    {
        $group->load('users');

        if ($group->users->count() < 2) {
            return null;
        }

        $socialQuestion = Question::where('type', 'social')->where('group_id', $group->id)->where('available_until', '>', now())->first();

        $question = null;

        if (! $socialQuestion) {
            // Obtener una pregunta social aleatoria que no haya sido usada en este grupo
            $socialQuestion = TemplateQuestion::where('type', 'social')
                ->where(function ($query) use ($group) {
                    $query->whereNull('used_at')
                        ->orWhereNotExists(function ($subquery) use ($group) {
                            $subquery->select(DB::raw(1))
                                ->from('questions')
                                ->whereColumn('questions.template_question_id', 'template_questions.id')
                                ->where('questions.group_id', $group->id);
                        });
                })
                ->inRandomOrder()
                ->first();

            if (! $socialQuestion) {
                Log::warning('No hay plantillas sociales disponibles para crear una pregunta', [
                    'group_id' => $group->id,
                ]);

                return null;
            }

            // crear la pregunta
            $question = Question::create([
                'title' => $socialQuestion->text,
                'description' => $socialQuestion->text,
                'type' => 'social',
                'points' => 100,
                'group_id' => $group->id,
                'available_until' => now()->addDay(),
                'template_question_id' => $socialQuestion->id,
            ]);

            foreach ($group->users as $user) {
                $questionOption = QuestionOption::create([
                    'question_id' => $question->id,
                    'text' => $user->name,
                    'is_correct' => false,
                    'user_id' => $user->id,
                ]);
            }
        } else {
            if ($socialQuestion->id == 42 || $socialQuestion->id == 340) {
                Log::info('Pregunta social 42: '.$socialQuestion->text);

                return $socialQuestion->load(['options', 'answers.user']);
            }
            // Actualizar opciones si hay nuevos usuarios
            $existingOptions = $socialQuestion->options->pluck('text')->toArray();
            $newUsers = $group->users->filter(function ($user) use ($existingOptions) {
                return ! in_array($user->name, $existingOptions);
            });

            foreach ($newUsers as $user) {
                QuestionOption::create([
                    'question_id' => $socialQuestion->id,
                    'text' => $user->name,
                    'is_correct' => false,
                    'user_id' => $user->id,
                ]);
            }
        }

        return $question?->load(['options', 'answers.user']);
    }

    public function testGenerateQuestions()
    {
        $group = Group::first();
        $matches = $this->footballDataService->getMatches($group->competition->type);
        $questions = $this->generateMatchQuestions($matches, $group);

        return response()->json($questions);
    }

    protected function generateQuestionsForMatches($matches, $group)
    {
        Log::info('Generando preguntas para partidos:', [
            'competition' => $group->competition->type,
            'total_matches' => count($matches),
        ]);

        $predictiveTemplates = TemplateQuestion::where('type', 'predictive')
            ->active()
            ->whereNull('used_at')
            ->orderBy('is_featured', 'desc')
            ->orderBy('id')
            ->take(5)
            ->get();

        $socialTemplates = TemplateQuestion::where('type', 'social')
            ->whereNull('used_at')
            ->orderBy('is_featured', 'desc')
            ->first();

        $questions = collect();

        // Si solo hay un partido, usaremos ese partido para todas las preguntas
        if (count($matches) === 1) {
            $match = $matches[0];
            foreach ($predictiveTemplates as $template) {
                $question = $this->createQuestionFromTemplate($template, $match, $group);
                if ($question) {
                    $questions->push($question);
                }
            }
        } else {
            usort($matches, function ($a, $b) {
                $aFeatured = $a['is_featured'] ?? false;
                $bFeatured = $b['is_featured'] ?? false;

                if ($aFeatured && ! $bFeatured) {
                    return -1;
                }
                if (! $aFeatured && $bFeatured) {
                    return 1;
                }

                return 0;
            });

            // Si hay menos de 5 partidos, generar más preguntas sobre el partido destacado
            $remainingQuestions = 5;
            $templateIndex = 0;

            foreach ($matches as $match) {
                $questionsForMatch = ($match['is_featured'] ?? false) ? min(3, $remainingQuestions) : 1;

                for ($i = 0; $i < $questionsForMatch && $templateIndex < count($predictiveTemplates); $i++) {
                    $template = $predictiveTemplates[$templateIndex++];
                    $question = $this->createQuestionFromTemplate($template, $match, $group);
                    if ($question) {
                        $questions->push($question);
                        $remainingQuestions--;
                    }
                }
            }
        }

        if ($socialTemplates && count($matches) > 0) {
            $socialQuestion = $this->createQuestionFromTemplate($socialTemplates, $matches[0], $group);
            if ($socialQuestion) {
                $questions->push($socialQuestion);
            }
        }

        return $questions;
    }

    protected function createQuestionFromTemplate($template, $match, $group)
    {
        try {
            if (! is_object($template)) {
                Log::warning('Template no es un objeto:', [
                    'template' => $template,
                    'match_id' => $match['id'],
                ]);

                return null;
            }

            if (! isset($template->text) || ! isset($template->type) || ! isset($template->options)) {
                Log::warning('Template incompleto:', [
                    'template' => $template,
                    'match_id' => $match['id'],
                ]);

                return null;
            }

            $questionText = str_replace(
                ['{{home_team}}', '{{away_team}}', '{{ home_team }}', '{{ away_team }}'],
                [$match['home_team'], $match['away_team'], $match['home_team'], $match['away_team']],
                $template->text
            );

            $options = collect($template->options)->map(function ($option) use ($match) {
                if (! isset($option['text'])) {
                    Log::warning('Opción sin texto:', [
                        'option' => $option,
                        'match_id' => $match['id'],
                    ]);

                    return null;
                }

                $optionText = str_replace(
                    ['{{home_team}}', '{{away_team}}', '{{ home_team }}', '{{ away_team }}'],
                    [$match['home_team'], $match['away_team'], $match['home_team'], $match['away_team']],
                    $option['text']
                );

                return [
                    'text' => $optionText,
                    'is_correct' => $option['is_correct'] ?? false,
                ];
            })->filter()->toArray();

            if (strpos($questionText, 'jugador') !== false) {
                try {
                    $homeTeamPlayers = $this->footballDataService->getTeamPlayers($match['{{home_team}}']);
                    $awayTeamPlayers = $this->footballDataService->getTeamPlayers($match['{{away_team}}']);

                    $randomHomeKeys = array_rand($homeTeamPlayers, min(2, count($homeTeamPlayers)));
                    $randomAwayKeys = array_rand($awayTeamPlayers, min(2, count($awayTeamPlayers)));

                    $randomHomeKeys = is_array($randomHomeKeys) ? $randomHomeKeys : [$randomHomeKeys];
                    $randomAwayKeys = is_array($randomAwayKeys) ? $randomAwayKeys : [$randomAwayKeys];

                    $options = [
                        ['text' => $homeTeamPlayers[$randomHomeKeys[0]]['player']['name'] ?? 'Jugador 1', 'is_correct' => false],
                        ['text' => $homeTeamPlayers[$randomHomeKeys[1] ?? $randomHomeKeys[0]]['player']['name'] ?? 'Jugador 2', 'is_correct' => false],
                        ['text' => $awayTeamPlayers[$randomAwayKeys[0]]['player']['name'] ?? 'Jugador 3', 'is_correct' => false],
                        ['text' => $awayTeamPlayers[$randomAwayKeys[1] ?? $randomAwayKeys[0]]['player']['name'] ?? 'Jugador 4', 'is_correct' => false],
                    ];

                    shuffle($options);
                } catch (\Exception $e) {
                    Log::error('Error al obtener jugadores:', [
                        'error' => $e->getMessage(),
                        'match' => $match,
                    ]);

                    return null;
                }
            }

            $availableUntil = Carbon::parse($match['date'])
                ->setTimezone('UTC')
                ->format('Y-m-d H:i:s');

            // Determinar puntos y si es destacada basado en el partido
            $isMatchFeatured = $match['is_featured'] ?? false;
            $points = $template->type === 'predictive' ? ($isMatchFeatured ? 600 : 300) : 0;

            $questionData = [
                'type' => $template->type,
                'title' => $questionText,
                'description' => $questionText,
                'competition_id' => $group->competition_id,
                'group_id' => $group->id,
                'match_id' => $match['id'],
                'available_until' => $availableUntil,
                'points' => $points,
                'is_featured' => $isMatchFeatured,
                'options' => $options,
                'template_question_id' => $template->id ?? null,
            ];

            if (! isset($questionData['title']) || ! isset($questionData['options'])) {
                Log::warning('Datos de pregunta incompletos:', [
                    'question_data' => $questionData,
                    'match_id' => $match['id'],
                ]);

                return null;
            }

            $question = Question::firstOrCreate([
                'title' => $questionData['title'],
                'group_id' => $questionData['group_id'],
                'match_id' => $questionData['match_id'],
                'template_question_id' => $questionData['template_question_id'],
            ], [
                'type' => $template->type,
                'title' => $questionData['title'],
                'description' => $questionData['description'],
                'competition_id' => $questionData['competition_id'],
                'group_id' => $questionData['group_id'],
                'match_id' => $questionData['match_id'],
                'available_until' => $availableUntil,
                'points' => $points,
                'is_featured' => $isMatchFeatured,
                'template_question_id' => $questionData['template_question_id'],
            ]);

            if ($template->type === 'predictive' && is_array($questionData['options'])) {
                foreach ($questionData['options'] as $option) {
                    QuestionOption::updateOrCreate(
                        [
                            'question_id' => $question->id,
                            'text' => $option['text'],
                        ],
                        [
                            'is_correct' => $option['is_correct'] ?? false,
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
                            'text' => $member->name,
                        ],
                        [
                            'is_correct' => false,
                        ]
                    );
                }
            }

            Log::info('Pregunta creada:', [
                'question_id' => $question->id,
                'match_id' => $match['id'],
                'title' => $questionText,
            ]);

            return $question->load('options');
        } catch (\Exception $e) {
            Log::error('Error al crear pregunta desde template:', [
                'error' => $e->getMessage(),
                'match_id' => $match['id'],
            ]);

            return null;
        }
    }

    /**
     * Actualiza el campo reward_or_penalty del grupo
     */
    public function updateRewardOrPenalty(Request $request, Group $group)
    {
        // Solo el creador del grupo (mismo criterio que la UI en group-chat y que editar el grupo)
        $this->authorize('update', $group);

        $request->validate([
            'reward_or_penalty' => 'required|string|max:1000',
        ]);

        $group->reward_or_penalty = $request->reward_or_penalty;
        $group->save();

        // Limpiar caché relevante
        Cache::forget("group_{$group->id}_show_data");

        return response()->json([
            'success' => true,
            'reward_or_penalty' => $group->reward_or_penalty,
        ]);
    }

    /**
     * Muestra los resultados de las últimas respuestas predictivas del usuario en el grupo
     */
    public function showPredictiveResults(Group $group)
    {
        // Verificar que el usuario sea miembro del grupo
        if (! $group->users->contains('id', auth()->id())) {
            throw new GroupAccessException(
                'No tienes acceso a este grupo',
                $group->id,
                auth()->id()
            );
        }

        // Obtener las últimas respuestas predictivas del usuario en este grupo con una sola query optimizada
        $predictiveAnswers = Answer::where('user_id', auth()->id())
            ->whereHas('question', function ($query) use ($group) {
                $query->where('group_id', $group->id)
                    ->where('type', 'predictive')
                    ->whereNotNull('result_verified_at'); // Solo preguntas con resultados verificados
            })
            ->with([
                'question' => function ($query) {
                    $query->with(['football_match', 'options']);
                },
                'questionOption',
            ])
            ->orderBy('created_at', 'desc')
            ->limit(20) // Últimas 20 respuestas
            ->get();

        // Obtener los IDs de las preguntas
        $questionIds = $predictiveAnswers->pluck('question_id')->unique();

        // Obtener todos los votos de todos los usuarios del grupo para esas preguntas en una sola query
        $allVotes = Answer::whereIn('question_id', $questionIds)
            ->whereHas('question', function ($query) use ($group) {
                $query->where('group_id', $group->id)
                    ->where('type', 'predictive')
                    ->whereNotNull('result_verified_at');
            })
            ->with([
                'user:id,name', // Solo cargar campos necesarios
                'questionOption:id,text',
            ])
            ->get()
            ->groupBy('question_id');

        // Agrupar por fecha para mejor organización
        $groupedAnswers = $predictiveAnswers->groupBy(function ($answer) {
            return $answer->question->football_match ?
                $answer->question->football_match->date->format('Y-m-d') :
                $answer->created_at->format('Y-m-d');
        });

        // Calcular estadísticas
        $stats = [
            'total_answers' => $predictiveAnswers->count(),
            'correct_answers' => $predictiveAnswers->where('is_correct', true)->count(),
            'total_points' => $predictiveAnswers->sum('points_earned'),
            'accuracy_percentage' => $predictiveAnswers->count() > 0 ?
                round(($predictiveAnswers->where('is_correct', true)->count() / $predictiveAnswers->count()) * 100, 1) : 0,
        ];

        // Pasar $allVotes a la vista
        return view('groups.predictive-results', compact('group', 'groupedAnswers', 'stats', 'allVotes'));
    }

    /**
     * Calculate user's current streak of consecutive days with predictions
     */
    protected function calculateUserStreak($user)
    {
        $answers = Answer::where('user_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->get();

        if ($answers->isEmpty()) {
            return 0;
        }

        $streak = 1;
        $lastDate = $answers->first()->created_at->startOfDay();

        foreach ($answers->skip(1) as $answer) {
            $answerDate = $answer->created_at->startOfDay();
            $dayDiff = (int) abs($lastDate->diffInDays($answerDate)); // Carbon 3: float con signo

            if ($dayDiff === 1) {
                $streak++;
                $lastDate = $answerDate;
            } elseif ($dayDiff > 1) {
                break;
            }
        }

        return $streak;
    }

    /**
     * Calculate user's prediction accuracy percentage
     */
    protected function calculateUserAccuracy($user)
    {
        $totalAnswers = Answer::where('user_id', $user->id)
            ->whereHas('question', function ($q) {
                $q->whereNotNull('result_verified_at');
            })
            ->count();

        if ($totalAnswers === 0) {
            return 0;
        }

        $correctAnswers = Answer::where('user_id', $user->id)
            ->where('is_correct', true)
            ->whereHas('question', function ($q) {
                $q->whereNotNull('result_verified_at');
            })
            ->count();

        return round(($correctAnswers / $totalAnswers) * 100);
    }

    /**
     * Get the next featured match from user's groups
     */
    protected function getFeaturedMatch($groups)
    {
        $competitionIds = $groups->pluck('competition_id')->filter()->unique();

        if ($competitionIds->isEmpty()) {
            return null;
        }

        return FootballMatch::whereIn('competition_id', $competitionIds)
            ->where('date', '>', now())
            ->with(['homeTeam', 'awayTeam', 'competition'])
            ->orderBy('date', 'asc')
            ->first();
    }

    /**
     * Get the featured public group (first active public group)
     *
     * @return Group|null
     */
    protected function getFeaturedPublicGroup()
    {
        $query = Group::public()
            ->active()
            ->with(['creator', 'competition'])
            ->withCount('users');

        $championsGroup = (clone $query)
            ->whereHas('competition', function ($competitionQuery) {
                $competitionQuery->where('type', 'champions');
            })
            ->latest()
            ->first();

        return $championsGroup ?? $query->latest()->first();
    }

    /**
     * C6: grupos publicos activos de champions/laliga/premier, el mas reciente de cada
     * competicion, en ese orden, con competition y users_count (consultas fijas).
     */
    protected function getFeaturedCompetitionGroups(): Collection
    {
        $order = ['champions', 'laliga', 'premier'];

        return Group::public()
            ->active()
            ->whereHas('competition', fn ($query) => $query->whereIn('type', $order))
            ->with('competition')
            ->withCount('users')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->unique(fn ($group) => $group->competition->type)
            ->sortBy(fn ($group) => array_search($group->competition->type, $order, true))
            ->values();
    }

    /**
     * Get the featured quiz group (first active quiz group)
     *
     * @return Group|null
     */
    protected function getFeaturedQuizGroup()
    {
        return Group::where('category', 'quiz')
            ->active()
            ->with('creator', 'users')
            ->orderBy('created_at', 'desc')
            ->first();
    }

    /**
     * Check if user has pending predictions in any group
     */
    protected function checkPendingPredictions($user, $groups)
    {
        $groupIds = $groups->pluck('id');

        $unansweredQuestions = Question::whereIn('group_id', $groupIds)
            ->where('available_until', '>', now())
            ->whereDoesntHave('answers', function ($q) use ($user) {
                $q->where('user_id', $user->id);
            })
            ->exists();

        return $unansweredQuestions;
    }

    /**
     * Get group ranking data for API
     */
    public function getRanking(Group $group)
    {
        // Verify user has access
        if (! $group->users->contains('id', auth()->id())) {
            return response()->json([
                'error' => 'No tienes acceso a este grupo',
            ], 403);
        }

        // Get ranked users with their stats
        $rankedUsers = $group->users()
            ->withCount([
                'answers as correct_answers' => function ($q) use ($group) {
                    $q->where('is_correct', true)
                        ->whereHas('question', function ($query) use ($group) {
                            $query->where('group_id', $group->id);
                        });
                },
            ])
            ->orderBy('total_points', 'desc')
            ->get()
            ->map(function ($user, $index) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'total_points' => $user->total_points ?? 0,
                    'correct_answers' => $user->correct_answers ?? 0,
                    'rank' => $index + 1,
                    'is_current_user' => $user->id === auth()->id(),
                ];
            });

        // Get current user stats
        $currentUser = $rankedUsers->firstWhere('is_current_user', true);

        return response()->json([
            'players' => $rankedUsers->values(),
            'stats' => [
                'total_players' => $rankedUsers->count(),
                'user_position' => $currentUser['rank'] ?? null,
                'user_points' => $currentUser['total_points'] ?? 0,
            ],
        ]);
    }

    /**
     * 🎮 Get Quiz Ranking - Ordenado por puntos (respuestas correctas) y tiempo de respuesta
     *
     * Para grupos tipo quiz (ej: MWC), retorna ranking con:
     * 1. Puntos totales (respuestas correctas) - DESCENDENTE
     * 2. Tiempo total de respuesta - ASCENDENTE (desempate)
     *
     * Tiempo total = Diferencia entre timestamp de ÚLTIMA respuesta y PRIMERA respuesta
     * Ej: Si respondiste Q1 a las 14:00 y Q10 a las 14:08 = 8 minutos total
     *
     * IMPORTANTE: Solo cuenta respuestas de categoría 'quiz', ignorando social/predictive
     */
    public function getQuizRanking(Group $group)
    {
        // Verify user has access or group is public
        $isPublicGroup = $group->category === 'quiz';
        if (! $isPublicGroup && ! $group->users->contains('id', auth()->id())) {
            return response()->json([
                'error' => 'No tienes acceso a este grupo',
            ], 403);
        }

        // Get all quiz questions in this group
        $quizQuestions = $group->questions()
            ->where('group_id', $group->id)
            ->where('type', 'quiz')
            ->pluck('id')
            ->toArray();

        if (empty($quizQuestions)) {
            return response()->json([
                'players' => [],
                'stats' => [
                    'total_players' => 0,
                    'user_position' => null,
                    'user_points' => 0,
                    'user_time' => 0,
                ],
            ]);
        }

        // 🎯 FIX: Filtrar SOLO respuestas para preguntas de este grupo específico
        $rankedUsers = User::query()
            ->whereHas('groups', function ($q) use ($group) {
                $q->where('group_id', $group->id);
            })
            ->selectRaw('users.id, users.name, users.avatar, users.avatar_cloudflare_id, users.avatar_provider')
            ->selectRaw('COALESCE(SUM(CASE WHEN answers.is_correct = 1 THEN answers.points_earned ELSE 0 END), 0) as total_points')
            ->selectRaw('COALESCE(TIMESTAMPDIFF(SECOND, MIN(answers.answered_at), MAX(answers.answered_at)), 0) as total_time_seconds')
            ->leftJoin('answers', function ($join) use ($quizQuestions) {
                $join->on('users.id', '=', 'answers.user_id')
                    ->whereIn('answers.question_id', $quizQuestions);  // 🎮 Solo respuestas de preguntas en este grupo
            })
            ->groupBy('users.id', 'users.name', 'users.avatar', 'users.avatar_cloudflare_id', 'users.avatar_provider')
            ->orderBy('total_points', 'desc')
            ->orderBy('total_time_seconds', 'asc')
            ->get()
            ->values()
            ->map(function ($user, $index) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'avatar' => $user->avatar,
                    'avatar_url' => $user->getAvatarUrl('medium'),  // 🌐 Include Cloudflare URL
                    'total_points' => $user->total_points ?? 0,
                    'total_time_seconds' => (int) $user->total_time_seconds,
                    'total_time_formatted' => $this->formatSeconds($user->total_time_seconds ?? 0),
                    'rank' => $index + 1,
                    'position' => ['🥇', '🥈', '🥉'][$index] ?? '•',
                    'is_current_user' => $user->id === auth()->id(),
                ];
            });

        // Get current user stats
        $currentUser = $rankedUsers->firstWhere('is_current_user', true);

        return response()->json([
            'players' => $rankedUsers->values(),
            'stats' => [
                'total_players' => $rankedUsers->count(),
                'user_position' => $currentUser['rank'] ?? null,
                'user_points' => $currentUser['total_points'] ?? 0,
                'user_time' => $currentUser['total_time_seconds'] ?? 0,
                'user_time_formatted' => $currentUser['total_time_formatted'] ?? '00:00:00',
            ],
        ]);
    }

    /**
     * 🎮 Show Quiz Ranking View - Retorna la vista HTML del ranking
     */
    public function showQuizRanking(Group $group)
    {
        // Verify group is quiz type
        if ($group->category !== 'quiz') {
            abort(404, 'Este grupo no es un quiz');
        }

        return view('groups.quiz-ranking', [
            'group' => $group,
        ]);
    }

    /**
     * Helper: Format seconds to mm:ss format
     */
    private function formatSeconds($seconds): string
    {
        $seconds = (int) $seconds;
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
    }

    public function getGroupsByMatch($matchId)
    {
        $match = FootballMatch::findOrFail($matchId);

        // Obtener los IDs de grupos que tengan preguntas vigentes para este match
        // (sin filtrar por competition_id del grupo, ya que puede estar en otra competición)
        $groupsWithQuestions = Question::where('match_id', $match->id)
            ->where('available_until', '>', now())
            ->pluck('group_id')
            ->unique();

        // Obtener detalles de esos grupos donde el usuario es miembro
        $groups = Group::whereIn('id', $groupsWithQuestions)
            ->with(['users', 'competition'])
            ->withCount(['users as members_count'])
            // Solo grupos donde el usuario es miembro
            ->whereHas('users', function ($q) {
                $q->where('user_id', auth()->id());
            })
            ->orderBy('members_count', 'desc')
            ->get();

        return response()->json([
            'match' => $match,
            'groups' => $groups,
            'competitionId' => $match->competition_id,
            'competitionName' => $match->competition->name ?? 'Competition',
        ]);
    }

    /**
     * C21: puntos del usuario en el grupo, para el modal de crear Pre Match (minimo de puntos).
     */
    protected function myGroupPointsData(Group $group): array
    {
        return [
            'myGroupPoints' => (int) DB::table('group_user')
                ->where('group_id', $group->id)
                ->where('user_id', auth()->id())
                ->value('points'),
        ];
    }

    /**
     * Show Pre Matches for a group
     */
    public function showPreMatches(Group $group)
    {
        // Verify user is member of the group
        if (! $group->users->contains('id', auth()->id())) {
            throw new GroupAccessException(
                'No tienes acceso a este grupo',
                $group->id,
                auth()->id()
            );
        }

        // Get all pre-matches for this group with related data
        $preMatches = $group->preMatches()
            ->with([
                'match',
                'creator:id,name,avatar',
                'propositions.user:id,name,avatar',
                'propositions.votes',
            ])
            ->orderByDesc('created_at')
            ->get();

        // Get penalties for this group
        $groupPenalties = GroupPenalty::where('group_id', $group->id)
            ->with(['user:id,name,avatar', 'preMatch'])
            ->get();

        return view('pre-match.group', [
            'group' => $group,
            'preMatches' => $preMatches,
            'groupPenalties' => $groupPenalties,
        ] + $this->myGroupPointsData($group));
    }

    /**
     * Contrato C9: lista de Pre Match del grupo en JSON (isla Vue).
     */
    public function preMatchesData(Group $group, GroupPreMatchesService $service)
    {
        if (! $group->isMemberOrAdmin(auth()->user())) {
            return response()->json([
                'error' => 'not_member',
                'message' => __('controllers.questions.not_member'),
            ], 403);
        }

        return response()->json($service->forGroup($group, auth()->user()));
    }

    /**
     * Contrato C10: detalle de un Pre Match en JSON (isla Vue).
     */
    public function preMatchDetailData(Group $group, PreMatch $preMatch, GroupPreMatchDetailService $service)
    {
        if (! $group->isMemberOrAdmin(auth()->user())) {
            return response()->json([
                'error' => 'not_member',
                'message' => __('controllers.questions.not_member'),
            ], 403);
        }

        if ((int) $preMatch->group_id !== (int) $group->id) {
            return response()->json(['error' => 'not_found', 'message' => 'Not found'], 404);
        }

        return response()->json($service->forUser($group, $preMatch, auth()->user()));
    }

    /**
     * Show detailed view of a Pre Match
     */
    public function showPreMatchDetail(Group $group, PreMatch $preMatch)
    {
        // Verify user is member of the group
        if (! $group->users->contains('id', auth()->id())) {
            throw new GroupAccessException(
                'No tienes acceso a este grupo',
                $group->id,
                auth()->id()
            );
        }

        // Verify the pre-match belongs to this group
        if ($preMatch->group_id !== $group->id) {
            abort(404);
        }

        // Load all related data
        $preMatch->load([
            'match:id,date,home_team,away_team,status',
            'creator:id,name,avatar',
            'group:id,name',
            'propositions' => function ($query) {
                $query->with([
                    'user:id,name,avatar',
                    'votes' => function ($q) {
                        // Load ALL votes (not just current user's) so counters display correctly
                        $q->with('user:id,name,avatar,avatar_cloudflare_id,avatar_provider');
                    },
                ])->orderByDesc('created_at');
            },
        ]);

        return view('pre-match.show', [
            'group' => $group,
            'preMatch' => $preMatch,
        ]);
    }
}
