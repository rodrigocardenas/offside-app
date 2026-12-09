@php
    // Las variables de tema ya están compartidas globalmente por el middleware
    // Solo validar que existan en caso de que se use el componente sin middleware
    $themeColors = $themeColors ?? [];
    $isDark = $themeColors['isDark'] ?? ($isDark ?? true);
    $bgPrimary = $themeColors['bgPrimary'] ?? ($bgPrimary ?? ($isDark ? '#0a2e2c' : '#f5f5f5'));
    $bgSecondary = $themeColors['bgSecondary'] ?? ($bgSecondary ?? ($isDark ? '#0f3d3a' : '#f5f5f5'));
    $bgTertiary = $themeColors['bgTertiary'] ?? ($bgTertiary ?? ($isDark ? '#1a524e' : '#ffffff'));
    $textPrimary = $themeColors['textPrimary'] ?? ($textPrimary ?? ($isDark ? '#ffffff' : '#333333'));
    $textSecondary = $themeColors['textSecondary'] ?? ($textSecondary ?? ($isDark ? '#b0b0b0' : '#999999'));
    $borderColor = $themeColors['borderColor'] ?? ($borderColor ?? ($isDark ? '#2a4a47' : '#e0e0e0'));
    $componentsBackground = $themeColors['componentsBackground'] ?? ($componentsBackground ?? ($isDark ? '#1a524e' : '#ffffff'));
    $buttonBgHover = $themeColors['buttonBgHover'] ?? ($buttonBgHover ?? ($isDark ? 'rgba(255,255,255,0.08)' : 'rgba(0, 0, 0, 0.04)'));
    $accentColor = $themeColors['accentColor'] ?? ($accentColor ?? '#00deb0');
    $accentDark = $themeColors['accentDark'] ?? ($accentDark ?? '#003b2f');

    $shareModalBg = $isDark ? '#10302d' : '#ffffff';
    $shareModalText = $isDark ? '#f1fff8' : '#333333';
    $shareModalBorder = $isDark ? '#1d4f4a' : '#e0e0e0';
    $shareTextareaBg = $isDark ? 'rgba(255,255,255,0.05)' : '#f5f5f5';
    $shareModalShadow = $isDark ? '0 14px 40px rgba(0, 0, 0, 0.55)' : '0 10px 40px rgba(0, 0, 0, 0.2)';
    $shareCloseColor = $isDark ? '#d5fdf0' : '#999999';

    // Zona horaria del usuario
    $userTimezone = auth()->user()->timezone ?? config('app.timezone');
    $nowUser = now()->setTimezone($userTimezone);
@endphp

@php
    $predictiveQuestions = $matchQuestions->where('type', 'predictive');
    $predictiveCount = $predictiveQuestions->count();
    $hasEnoughMembers = $group->users->count() >= 2;
    $themeColorsData = compact('isDark', 'bgPrimary', 'bgSecondary', 'bgTertiary', 'textPrimary', 'textSecondary', 'borderColor', 'accentColor', 'accentDark', 'componentsBackground', 'buttonBgHover');
    // Diapositiva extra: pregunta social (grupo privado con >= 2 miembros) o invitacion a sumar miembros
    $hasSocialSlide = $hasEnoughMembers && !$group->isPublic() && ($socialQuestion ?? false);
    $hasInviteSlide = !$hasEnoughMembers && !$group->isPublic();
    $hasExtraSlide = $hasSocialSlide || $hasInviteSlide;
    // El carrusel solo existe si hay preguntas. Con 0 preguntas antes se montaba un carrusel con
    // el aviso vacio + la diapositiva de invitacion (grupos de 1 miembro): la fila tomaba la altura
    // de esa diapositiva y quedaba un hueco alto con flechas. Ver T24.
    $slideCount = $predictiveCount > 0 ? $predictiveCount + ($hasExtraSlide ? 1 : 0) : 0;
@endphp

@if($predictiveCount === 0)
    {{-- 0 preguntas: aviso compacto, sin carrusel, flechas, indicadores ni hueco --}}
    <div class="mt-1">
        <div class="questions-empty {{ $isDark ? 'questions-empty--dark' : '' }}">
            <span class="questions-empty__icon" aria-hidden="true"><i class="fas fa-inbox"></i></span>
            <p class="questions-empty__text">{{ __('views.groups.no_available_questions') }}</p>
        </div>

        {{-- Si hay una pregunta social real, se muestra suelta debajo (la invitacion a sumar miembros se omite sin preguntas) --}}
        @if($hasSocialSlide)
            <div class="questions-standalone">
                <x-groups.group-social-question :social-question="$socialQuestion" :user-answers="$userAnswers" :theme-colors="$themeColorsData" />
            </div>
        @endif
    </div>
@else
@php
    // Isla Vue (contrato C5). Datos que el GET no trae y la tarjeta necesita: reacciones y competicion.
    $groupQuestionsExtras = $predictiveQuestions->mapWithKeys(function ($question) {
        $reactions = isset($question->templateQuestion) ? $question->templateQuestion->userReactions->where('id', auth()->id()) : collect();

        return [(string) $question->id => [
            'template_question_id' => $question->template_question_id,
            'liked' => $reactions->where('pivot.reaction', 'like')->isNotEmpty(),
            'disliked' => $reactions->where('pivot.reaction', 'dislike')->isNotEmpty(),
            'competition' => $question->football_match?->competition_name,
        ]];
    });
    $groupQuestionsI18n = [
        'prediction_of_the_day' => __('views.groups.prediction_of_the_day'),
        'matchday' => __('views.groups.matchday'),
        'question_disabled' => __('views.groups.question_disabled'),
        'match_finished' => __('views.groups.match_finished'),
        'no_questions' => __('views.groups.no_available_questions'),
        'points_suffix' => __('views.group_questions.points_suffix'),
        'closed' => __('views.group_questions.closed'),
        'closes_in' => __('views.group_questions.closes_in'),
        'time_up' => __('views.group_questions.time_up'),
        'saving' => __('views.group_questions.saving'),
        'saved' => __('views.group_questions.saved'),
        'your_answer' => __('views.group_questions.your_answer'),
        'correct_answer' => __('views.group_questions.correct_answer'),
        'votes_pct' => __('views.group_questions.votes_pct'),
        'voted_by' => __('views.group_questions.voted_by'),
        'voters_more' => __('views.group_questions.voters_more'),
        'share' => __('views.group_questions.share'),
        'like' => __('views.group_questions.like'),
        'dislike' => __('views.group_questions.dislike'),
        'previous' => __('views.group_questions.previous'),
        'next' => __('views.group_questions.next'),
        'carousel_label' => __('views.group_questions.carousel_label'),
        'slide_label' => __('views.groups.carousel_slide'),
        'go_to_slide' => __('views.group_questions.go_to_slide'),
        'error_question_closed' => __('views.group_questions.error_question_closed'),
        'error_already_answered' => __('views.group_questions.error_already_answered'),
        'error_not_member' => __('views.group_questions.error_not_member'),
        'error_invalid_option' => __('views.group_questions.error_invalid_option'),
        'error_session_expired' => __('views.group_questions.error_session_expired'),
        'error_network' => __('views.group_questions.error_network'),
        'error_generic' => __('views.group_questions.error_generic'),
        'reload' => __('views.group_questions.reload'),
        'login' => __('views.group_questions.login'),
        'retry' => __('views.group_questions.retry'),
    ];
    $groupQuestionsShareTemplate = ($group->is_world_cup ?? false)
        ? route('wc.resultado', ['match' => '__MATCH__'])
        : '';

    // T43: las tarjetas usan el MISMO fondo que el hero del grupo, con scrim oscuro.
    $groupQuestionsBackground = (require resource_path('views/components/groups/group-background.php'))['for']($group);

    // Paleta del fallback Blade sobre imagen (texto blanco, superficies translucidas). $themeColorsData
    // ya se calculo arriba con los colores del tema, asi que la pregunta social y el JSON de Vue no cambian.
    $componentsBackground = "linear-gradient(180deg, rgba(3, 16, 24, 0.78), rgba(3, 16, 24, 0.88)), url('" . e($groupQuestionsBackground) . "') center / cover no-repeat";
    $textPrimary = '#ffffff';
    $textSecondary = 'rgba(255, 255, 255, 0.82)';
    $bgSecondary = 'rgba(255, 255, 255, 0.14)';
    $borderColor = 'rgba(255, 255, 255, 0.28)';
    $buttonBgHover = 'rgba(255, 255, 255, 0.24)';
    $bgTertiary = 'rgba(0, 0, 0, 0.55)';
@endphp
<div class="group-questions-mount"
     data-island
     data-group-questions
     data-questions-url="{{ route('groups.questions.index', $group) }}"
     data-answer-url-template="{{ url('/questions') }}/{id}/answer"
     data-csrf-token="{{ csrf_token() }}"
     data-is-dark="{{ $isDark ? 'true' : 'false' }}"
     data-timezone="{{ $userTimezone }}"
     data-locale="{{ app()->getLocale() }}"
     data-default-crest="{{ asset('images/default-crest.png') }}"
     data-login-url="{{ route('login') }}"
     data-share-url-template="{{ $groupQuestionsShareTemplate }}"
     data-extras='@json($groupQuestionsExtras)'
     data-i18n='@json($groupQuestionsI18n)'
     data-theme='@json($themeColorsData)'
     data-background-url="{{ $groupQuestionsBackground }}">
{{-- Fallback sin JS (o si falla la carga): el carrusel Blade de siempre. Vue lo retira al tener datos. --}}
<div class="mt-1" data-gq-fallback>
    <!-- Título de Preguntas -->
    {{-- <div class="flex items-center gap-2 mb-6 px-4">
        <i class="fas fa-star" style="color: {{ $accentColor }};"></i>
        <h2 class="text-base font-semibold" style="color: {{ $textPrimary }};">{{ __('views.groups.available_questions') }}</h2>
    </div> --}}

    <!-- Carrusel de preguntas -->
    <div class="relative flex items-center">
        <!-- Carrusel -->
        <div class="overflow-x-auto hide-scrollbar snap-x snap-mandatory flex space-x-4 flex-1 px-1 pb-4" id="predictiveQuestionsCarousel">
            @foreach($predictiveQuestions as $question)
                @php
                    $questionExpired = $question->available_until->setTimezone($userTimezone)->addHours(4) < $nowUser;
                    $shouldDim = $question->is_disabled || $questionExpired;
                    $userHasAnswered = $question->answers->firstWhere('user_id', auth()->id());
                    $isWorldCupGroup = (bool) ($group->is_world_cup ?? false);
                    $matchId = $question->football_match?->id;
                    $canSharePrediction = $isWorldCupGroup && !is_null($userHasAnswered) && !empty($matchId);
                    $sharePredictionUrl = $canSharePrediction ? route('wc.resultado', $matchId) : null;
                @endphp
                <!-- Prediction Section (Similar to HTML design) -->
                <div class="snap-center flex-none w-full rounded-2xl p-5 border shadow-sm" id="question{{ $question->id }}" style="background: {{ $componentsBackground }}; border-color: {{ ($question->is_featured ?? false) ? $accentColor : $borderColor }}; border-width: {{ ($question->is_featured ?? false) ? '2px' : '1px' }}; min-width: 300px; {{ $shouldDim ? 'opacity-60;' : '' }}">
    <span id="question-{{ $question->id }}" class="question-anchor" aria-hidden="true"></span>

                <!-- Prediction Header -->
                <div class="text-center mb-5">
                    <div class="inline-block px-4 py-1.5 rounded-full text-xs font-bold uppercase tracking-wider mb-3" style="background: {{ $accentColor }}; color: #000;">
                        @if($question->is_featured ?? false)
                            ⭐ {{ __('views.groups.prediction_of_the_day') }}
                        @else
                            {{ __('views.groups.prediction_of_the_day') }}
                        @endif
                    </div>
                    <div class="text-xs mb-4" style="color: {{ $textSecondary }};">
                        <i class="fas fa-circle" style="color: {{ $accentColor }}; font-size: 3px;"></i>
                        {{ $question->football_match?->competition_name }} • {{ __('views.groups.matchday') }} {{ $question->football_match->matchday ?? 'TBD' }}
                        @if($question->is_featured ?? false)
                            <span style="color: {{ $accentColor }}; font-weight: bold; margin-left: 4px;">• 600 pts</span>
                        @else
                            <span style="color: {{ $textSecondary }}; margin-left: 4px;">• 300 pts</span>
                        @endif
                    </div>
                </div>

                <!-- Match Info -->
                @if($question->football_match)
                    @if($question->templateQuestion?->homeTeam)
                        <div class="flex items-center justify-center gap-4 mb-5">
                            <div class="flex flex-col items-center gap-1">
                                <img src="{{ (!empty($question->templateQuestion->homeTeam?->crest_url)) ? $question->templateQuestion->homeTeam->crest_url : asset('images/default-crest.png') }}" alt="{{ $question->templateQuestion->homeTeam->name }}" class="w-16 h-16 object-contain" title="{{ $question->templateQuestion->homeTeam?->name }}" onerror="this.src='{{ asset('images/default-crest.png') }}'">
                                <span class="text-xs font-medium" style="color: {{ $textPrimary }};">{{ Str::limit($question->templateQuestion->homeTeam->name, 20, '') }}</span>
                            </div>
                                <span class="text-sm font-bold" style="color: {{ $accentColor }};">@userTime($question->football_match->date, 'H:i')</span>
                            <div class="flex flex-col items-center gap-1">
                                <img src="{{ (!empty($question->templateQuestion->awayTeam?->crest_url)) ? $question->templateQuestion->awayTeam->crest_url : asset('images/default-crest.png') }}" alt="{{ $question->templateQuestion->awayTeam->name }}" class="w-16 h-16 object-contain" title="{{ $question->templateQuestion->awayTeam?->name }}" onerror="this.src='{{ asset('images/default-crest.png') }}'">
                                <span class="text-xs font-medium" style="color: {{ $textPrimary }};">{{ Str::limit($question->templateQuestion->awayTeam->name, 20, '') }}</span>
                            </div>
                        </div>
                    @else
                        <div class="flex items-center justify-center gap-4 mb-5">
                            <div class="flex flex-col items-center gap-1">
                                <img src="{{ (!empty($question->football_match->homeTeam?->crest_url)) ? $question->football_match->homeTeam->crest_url : asset('images/default-crest.png') }}" alt="{{ $question->football_match->homeTeam?->name }}" class="w-16 h-16 object-contain" title="{{ $question->football_match->homeTeam?->name }}" onerror="this.src='{{ asset('images/default-crest.png') }}'">
                                <span class="text-xs font-medium" style="color: {{ $textPrimary }};">{{ Str::limit($question->football_match->homeTeam->name ?? $question->football_match->home_team, 20, '') }}</span>
                            </div>
                            <span class="text-sm font-bold" style="color: {{ $accentColor }};">@userTime($question->football_match->date, 'H:i')</span>
                            <div class="flex flex-col items-center gap-1">
                                <img src="{{ (!empty($question->football_match->awayTeam?->crest_url)) ? $question->football_match->awayTeam->crest_url : asset('images/default-crest.png') }}" alt="{{ $question->football_match->awayTeam?->name }}" class="w-16 h-16 object-contain" title="{{ $question->football_match->awayTeam?->name }}" onerror="this.src='{{ asset('images/default-crest.png') }}'">
                                <span class="text-xs font-medium" style="color: {{ $textPrimary }};">{{ Str::limit($question->football_match->awayTeam->name ?? $question->football_match->away_team, 20, '') }}</span>
                            </div>
                        </div>
                    @endif
                @endif

                <!-- Question Title -->
                <div class="text-base font-bold text-center mb-5" style="color: {{ $accentColor }};">
                    {{ $question->title }}
                </div>

                @php
                    // Verificar si el partido ha comenzado (comparar en zona horaria del usuario)
                    $matchHasStarted = $question->football_match && $question->football_match->date->setTimezone($userTimezone) <= $nowUser;
                @endphp

                <!-- Options (Answers) -->
                @if((!isset($userHasAnswered) && $question->available_until->setTimezone($userTimezone)->addHours(4) > $nowUser && !$question->is_disabled && !$matchHasStarted) || (isset($userHasAnswered) && (int) abs($userHasAnswered->updated_at->setTimezone($userTimezone)->diffInMinutes($nowUser)) <= 5 && $question->can_modify && !$matchHasStarted))
                    <form action="{{ route('questions.answer', $question) }}" method="POST" class="group-question-form">
                        @csrf
                        <div class="grid grid-cols-2 gap-3 mb-5">
                            @foreach($question->options->sortBy('text') as $option)
                                @php
                                    $answers = $question->answers->where('question_option_id', $option->id);
                                    $isStacked = $answers->count() > 2;
                                    $allNames = $answers->pluck('user.name')->implode(', ');
                                @endphp
                                <label class="option-label w-full py-3 px-2 border rounded-xl text-xs transition-all cursor-pointer" style="background: {{ $bgSecondary }}; color: {{ $textPrimary }}; border-color: {{ $borderColor }}; display: flex; justify-content: space-between; align-items: center; gap: 0.5rem;" onmouseover="this.style.borderColor='{{ $accentColor }}'; this.style.backgroundColor='{{ $buttonBgHover }}'" onmouseout="this.style.borderColor='{{ $borderColor }}'; this.style.backgroundColor='{{ $bgSecondary }}'">
                                    <input type="radio" name="question_option_id" value="{{ $option->id }}" style="display: none;" onchange="this.closest('form').submit();">
                                    <span style="pointer-events: none; flex: 1; text-align: center;">{{ $option->text }}</span>
                                    <div style="display: flex; align-items: center;">
                                        @if($answers->count() > 0)
                                            <div class="flex items-center {{ $isStacked ? '-space-x-4' : 'space-x-1' }}" @if($isStacked) title="Votaron: {{ $allNames }}" @endif>
                                                @foreach($answers->take(3) as $answer)
                                                    <img src="{{ $answer->user->getAvatarUrl('small') }}"
                                                         alt="{{ $answer->user->name }}"
                                                         class="w-5 h-5 rounded-full border border-white shadow-sm object-cover {{ $isStacked ? 'ring-1 ring-white' : '' }}"
                                                         title="{{ $answer->user->name }}"
                                                         style="pointer-events: none;"
                                                         loading="lazy">
                                                @endforeach
                                                @if($isStacked && $answers->count() > 3)
                                                    <span class="text-xs font-bold ml-1" style="color: {{ $textSecondary }}; pointer-events: none;">+{{ $answers->count() - 3 }}</span>
                                                @endif
                                            </div>
                                        @endif
                                    </div>
                                </label>
                            @endforeach
                        </div>
                    </form>

                    @php
                        $isQuestionActive = $question->available_until->setTimezone($userTimezone)->addHours(4)->greaterThan($nowUser);
                    @endphp
                    <!-- Timer -->
                    <div class="text-center text-sm font-semibold" style="color: {{ $accentColor }};">
                        <i class="fas fa-clock"></i>
                        @if($question->is_disabled)
                            {{ __('views.groups.question_disabled') }}
                        @elseif($isQuestionActive)
                            <span class="countdown" data-time="{{ $question->available_until->addHours(4)->toIso8601String() }}"></span>
                        @else
                            {{ __('views.groups.match_finished') }}
                        @endif
                    </div>
                @else
                    <!-- Display Results -->
                    <div class="grid grid-cols-2 gap-3 mb-5">
                        @foreach($question->options->sortBy('text') as $option)
                            @php
                                $answers = $question->answers->where('question_option_id', $option->id);
                                $isStacked = $answers->count() > 2;
                                $allNames = $answers->pluck('user.name')->implode(', ');
                                $optionBg = $bgSecondary;
                                $optionColor = $textPrimary;
                                if ($question->available_until->setTimezone($userTimezone)->addHours(4) > $nowUser && !$question->is_disabled) {
                                    if ($userHasAnswered && $userHasAnswered->id == $option->id) {
                                        $optionBg = $accentDark;
                                        $optionColor = '#ffffff';
                                    }
                                } else {
                                    if ($option->is_correct) {
                                        $optionBg = '#1e7e34';
                                        $optionColor = '#ffffff';
                                    } elseif ($userHasAnswered && $userHasAnswered->id == $option->id) {
                                        $optionBg = '#c82333';
                                        $optionColor = '#ffffff';
                                    }
                                }
                            @endphp
                            <div class="w-full py-3 px-2 border rounded-xl text-xs font-medium" style="background: {{ $optionBg }}; color: {{ $optionColor }}; border-color: {{ $borderColor }}; display: flex; justify-content: space-between; align-items: center;">
                                <span>{{ $option->text }}</span>
                                <div style="display: flex; align-items: center;">
                                    @if($answers->count() > 0)
                                        <div class="flex items-center {{ $isStacked ? '-space-x-4' : 'space-x-1' }}" @if($isStacked) title="Votaron: {{ $allNames }}" @endif>
                                            @foreach($answers->take(3) as $answer)
                                                @if($answer->user?->avatar && !$answer->user->is_guest)
                                                    <img src="{{ $answer->user->avatar_url }}"
                                                         alt="{{ $answer->user->name }}"
                                                         class="w-5 h-5 rounded-full border border-white shadow-sm object-cover {{ $isStacked ? 'ring-1 ring-white' : '' }}"
                                                         title="{{ $answer->user->name }}"
                                                         style="pointer-events: none;">
                                                @else
                                                    @php
                                                        $initials = '';
                                                        $nameParts = explode(' ', $answer->user?->name ?? '');
                                                        foreach($nameParts as $part) {
                                                            $initials .= strtoupper(substr($part, 0, 1));
                                                        }
                                                        $colors = ['#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#ec4899'];
                                                        $color = $colors[array_rand($colors)];
                                                    @endphp
                                                    <div class="w-5 h-5 rounded-full text-white flex items-center justify-center text-xs font-bold border border-white shadow-sm {{ $isStacked ? 'ring-1 ring-white' : '' }}"
                                                         style="background: {{ $color }}; pointer-events: none;"
                                                         title="{{ $answer->user->name }}">
                                                        {{ substr($initials, 0, 1) }}
                                                    </div>
                                                @endif
                                            @endforeach
                                            @if($isStacked && $answers->count() > 3)
                                                <span class="text-xs font-bold ml-1" style="color: {{ $textSecondary }}; pointer-events: none;">+{{ $answers->count() - 3 }}</span>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>

                    @php
                        $isQuestionActive2 = $question->available_until->setTimezone($userTimezone)->addHours(4)->greaterThan($nowUser);
                    @endphp
                    <!-- Timer -->
                    <div class="text-center text-sm font-semibold" style="color: {{ $accentColor }};">
                        <i class="fas fa-clock"></i>
                        @if($question->is_disabled)
                            {{ __('views.groups.question_disabled') }}
                        @elseif($isQuestionActive2)
                            <span class="countdown" data-time="{{ $question->available_until->addHours(4)->toIso8601String() }}"></span>
                        @else
                            {{ __('views.groups.match_finished') }}
                        @endif
                    </div>
                @endif

                <!-- Like/Dislike Buttons -->
                <div class="flex items-center justify-between gap-3 mt-4">
                    @if($canSharePrediction)
                        <a href="{{ $sharePredictionUrl }}"
                           class="inline-flex items-center justify-center w-8 h-8 rounded-full transition-all"
                           style="background: {{ $bgSecondary }}; color: {{ $textSecondary }}; border: 1px solid {{ $borderColor }};"
                           title="Compartir prediccion"
                           aria-label="Compartir prediccion"
                           onmouseover="this.style.color='{{ $accentColor }}'; this.style.borderColor='{{ $accentColor }}'; this.style.backgroundColor='{{ $buttonBgHover }}'"
                           onmouseout="this.style.color='{{ $textSecondary }}'; this.style.borderColor='{{ $borderColor }}'; this.style.backgroundColor='{{ $bgSecondary }}'">
                            <i class="fas fa-share-alt text-xs"></i>
                        </a>
                    @else
                        <span></span>
                    @endif
                    @php
                        $userLiked = isset($question->templateQuestion) && $question->templateQuestion->userReactions->where('id', auth()->id())->where('pivot.reaction', 'like')->isNotEmpty();
                        $userDisliked = isset($question->templateQuestion) && $question->templateQuestion->userReactions->where('id', auth()->id())->where('pivot.reaction', 'dislike')->isNotEmpty();
                    @endphp
                    <div class="flex items-center gap-3">
                        <button type="button"
                                class="like-btn text-sm transition-colors"
                                data-question-id="{{ $question->id }}"
                                data-template-question-id="{{ $question->template_question_id }}"
                                data-default-color="{{ $textSecondary }}"
                                data-active-color="{{ $accentColor }}"
                                style="color: {{ $userLiked ? $accentColor : $textSecondary }};">
                            <i class="fas fa-thumbs-up"></i>
                        </button>
                        <button type="button"
                                class="dislike-btn text-sm transition-colors"
                                data-question-id="{{ $question->id }}"
                                data-template-question-id="{{ $question->template_question_id }}"
                                data-default-color="{{ $textSecondary }}"
                                data-active-color="#ef4444"
                                style="color: {{ $userDisliked ? '#ef4444' : $textSecondary }};">
                            <i class="fas fa-thumbs-down"></i>
                        </button>
                    </div>
                </div>
            </div>
        @endforeach

            <!-- Pregunta Social o Invitación de Miembros -->
            @if($hasEnoughMembers && !$group->isPublic())
                @if($socialQuestion ?? false)
                    <div class="snap-center flex-none w-full" style="min-width: 300px;" data-gq-extra-slide>
                        <x-groups.group-social-question :social-question="$socialQuestion" :user-answers="$userAnswers" :theme-colors="$themeColorsData" />
                    </div>
                @endif
            @elseif ($group->isPublic())
                {{-- <span class="snap-center flex-none w-full rounded-2xl p-5 border shadow-sm text-center" style="background: {{ $componentsBackground }}; border-color: {{ $borderColor }}; min-width: 300px; color: {{ $textSecondary }};">
                </span> --}}
            @else
                <!-- Slide de Invitación para Agregar Miembros -->
                <div data-gq-extra-slide class="snap-center flex-none w-full rounded-2xl p-5 border shadow-sm" style="background: {{ $componentsBackground }}; border-color: {{ $borderColor }}; min-width: 300px;">
                    <div class="text-center mb-5">
                        <div class="inline-block px-4 py-1.5 rounded-full text-xs font-bold uppercase tracking-wider mb-3" style="background: {{ $accentColor }}; color: #000;">
                            {{ __('views.groups.social_questions') }}
                        </div>
                        <div class="text-xs mb-4" style="color: {{ $textSecondary }};">
                            <i class="fas fa-circle" style="color: {{ $accentColor }}; font-size: 3px;"></i>
                            {{ __('views.groups.coming_soon') }}
                        </div>
                    </div>

                    <div class="flex flex-col items-center justify-center gap-4 py-8">
                        <div class="text-5xl" style="color: {{ $accentColor }};">
                            <i class="fas fa-users"></i>
                        </div>
                        <div>
                            <h3 class="text-base font-bold text-center mb-2" style="color: {{ $textPrimary }};">
                                {{ __('views.groups.add_more_members') }}
                            </h3>

                            <p class="text-xs text-center" style="color: {{ $textSecondary }};">
                                {{ __('views.groups.social_questions_description') }}
                            </p>
                        </div>
                    </div>

                    <div class="mt-4 p-3 rounded-lg text-xs font-medium text-center" style="background: {{ $bgSecondary }}; color: {{ $textSecondary }}; border: 1px solid {{ $borderColor }};">
                        {{ __('views.groups.current_members') }}: <span style="color: {{ $accentColor }}; font-bold;">{{ $group->users->count() }}/2</span>
                    </div>
                </div>
            @endif
        </div>

        @if($slideCount > 1)
        <!-- Flecha Izquierda -->
        <button class="absolute left-0 z-10 rounded-full p-2 shadow-md hover:shadow-lg transition-all" style="background: {{ $bgTertiary }}; color: {{ $accentColor }}; top: 50%; transform: translateY(-50%);" onclick="document.getElementById('predictiveQuestionsCarousel').scrollBy({left: -300, behavior: 'smooth'})">
            <i class="fas fa-chevron-left text-lg"></i>
        </button>

        <!-- Flecha Derecha -->
        <button class="absolute right-0 z-10 rounded-full p-2 shadow-md hover:shadow-lg transition-all" style="background: {{ $bgTertiary }}; color: {{ $accentColor }}; top: 50%; transform: translateY(-50%);" onclick="document.getElementById('predictiveQuestionsCarousel').scrollBy({left: 300, behavior: 'smooth'})">
            <i class="fas fa-chevron-right text-lg"></i>
        </button>
        @endif
    </div>

        <!-- Indicadores de navegación (uno por diapositiva, solo si hay mas de una) -->
        @if($slideCount > 1)
        <div class="flex justify-center gap-1">
            @for($index = 0; $index < $slideCount; $index++)
                <button type="button" class="w-2 h-2 rounded-full question-indicator transition-all" style="background: {{ $borderColor }};" data-index="{{ $index }}" aria-label="{{ $index + 1 }} / {{ $slideCount }}"></button>
            @endfor
        </div>
        @endif
    </div>
</div>
</div>{{-- /[data-group-questions] --}}
@endif

{{-- El modal de invitacion (#inviteModal / #inviteMessage / showInviteModal) vive solo en groups/show. --}}
