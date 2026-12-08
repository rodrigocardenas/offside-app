@props([
    'featuredGroup' => null,
    'onboarding' => null,
])

@php
    $currentUser = auth()->user();
    $isDark = ($currentUser->theme_mode ?? 'light') === 'dark';
    $totalSteps = 5;

    // Estado del onboarding (contrato C1). Sin $onboarding el wizard no se abre solo.
    $onboarding = is_array($onboarding) ? $onboarding : [];
    $shouldShow = (bool) ($onboarding['show'] ?? false);
    $initialStep = min(max((int) ($onboarding['step'] ?? 1), 1), $totalSteps);

    // C1.1: si no hay equipos que elegir, el paso 2 se salta (no se muestra ni se cuenta).
    // La numeracion de los PATCH sigue siendo la fija de C1 (1..5); solo cambia la visible.
    // Sin la clave (datos antiguos) se asume disponible, como en T13.
    $favoriteTeamAvailable = (bool) ($onboarding['favorite_team_available'] ?? true);
    $hasNationalTeams = (bool) ($onboarding['has_national_teams'] ?? true);
    // C1.2: los pasos visibles los manda el backend en `steps` (invitado [1,2,5], normal [1,2,3,4,5]).
    // Fallback al calculo de C1.1 si no vienen o no son validos.
    $backendSteps = collect($onboarding['steps'] ?? [])
        ->map(fn ($step) => (int) $step)
        ->filter(fn ($step) => $step >= 1 && $step <= $totalSteps)
        ->unique()
        ->sort()
        ->values()
        ->all();
    $visibleSteps = $backendSteps ?: ($favoriteTeamAvailable ? [1, 2, 3, 4, 5] : [1, 3, 4, 5]);
    $isInvitee = ($onboarding['source'] ?? null) === 'invite';
    $inviteGroup = $isInvitee && is_array($onboarding['invite_group'] ?? null) && ! empty($onboarding['invite_group']['id'])
        ? $onboarding['invite_group']
        : null;
    if (! in_array($initialStep, $visibleSteps, true)) {
        $initialStep = collect($visibleSteps)->first(fn ($visible) => $visible > $initialStep) ?? end($visibleSteps);
    }
    $visiblePosition = fn (int $step) => (int) array_search($step, $visibleSteps, true) + 1;
    $hasFavoriteTeam = (bool) ($onboarding['has_favorite_team'] ?? false);
    $isFeaturedGroupMember = (bool) ($onboarding['is_member_featured'] ?? ($featuredGroup && $currentUser->groups->contains($featuredGroup->id)));
    $hasOwnGroup = (bool) ($onboarding['has_own_group'] ?? false);
    $firstPrediction = $onboarding['first_prediction'] ?? null;
    $competitions = collect($onboarding['competitions'] ?? []);
    $isChampions = $featuredGroup?->competition?->type === 'champions';

    $predictionClosesAt = null;
    if ($firstPrediction && ! empty($firstPrediction['available_until'])) {
        $predictionClosesAt = \Illuminate\Support\Carbon::parse($firstPrediction['available_until']);
    }

    $wizardConfig = [
        'show' => $shouldShow,
        'step' => $initialStep,
        'totalSteps' => $totalSteps,
        'visibleSteps' => $visibleSteps,
        'updateUrl' => route('onboarding.update'),
        'favoriteTeamUrl' => route('onboarding.favorite-team'),
        'clubsUrlTemplate' => route('profile.clubs', ['competitionId' => '__COMPETITION__']),
        'nationalTeamsUrl' => route('profile.national-teams'),
        'i18n' => [
            'teamPlaceholder' => __('views.wizard.team_placeholder'),
            'loadingTeams' => __('views.wizard.loading_teams'),
            'teamsLoadError' => __('views.wizard.teams_load_error'),
            'noTeams' => __('views.wizard.no_teams'),
            'saving' => __('views.wizard.saving'),
            'saveFavoriteTeam' => __('views.wizard.save_favorite_team'),
            'favoriteTeamError' => __('views.wizard.favorite_team_error'),
        ],
    ];
@endphp

<div
    id="welcomeWizard"
    class="welcome-wizard {{ $isDark ? 'welcome-wizard--dark' : '' }}"
    aria-hidden="true"
    role="dialog"
    aria-modal="true"
    aria-labelledby="welcomeWizardTitle"
>
    <header class="welcome-wizard__topbar">
        <div class="welcome-wizard__brand">
            <span class="welcome-wizard__brand-mark" aria-hidden="true"><i class="fas fa-futbol"></i></span>
            <span class="welcome-wizard__brand-text">Offside Club<small>{{ __('views.wizard.welcome') }}</small></span>
        </div>

        <div class="welcome-wizard__progress" aria-label="{{ __('views.wizard.step') }}">
            @foreach($visibleSteps as $step)
                <button class="wizard-dot {{ $step === $initialStep ? 'active' : '' }}" type="button" data-step="{{ $step }}" onclick="goToWizardStep({{ $step }})" aria-label="{{ __('views.wizard.step') }} {{ $visiblePosition($step) }}"></button>
            @endforeach
        </div>

        <button class="welcome-wizard__close" type="button" onclick="closeWizard()" aria-label="{{ __('views.wizard.close') }}" title="{{ __('views.wizard.close') }}">
            <i class="fas fa-times" aria-hidden="true"></i>
        </button>
    </header>

    <main class="welcome-wizard__stage">
        <div class="welcome-wizard__content">
            {{-- 1. Bienvenida --}}
            <section class="wizard-step" data-step="1" aria-hidden="false">
                <div class="welcome-wizard__icon" aria-hidden="true"><i class="fas fa-futbol"></i></div>
                <p class="welcome-wizard__eyebrow">Offside Club</p>
                <h2 id="welcomeWizardTitle">{{ __('views.wizard.welcome') }}</h2>
                @if($inviteGroup)
                    <p class="welcome-wizard__copy">{{ __('views.wizard.welcome_invite_text', ['group' => $inviteGroup['name'] ?? '']) }}</p>
                @else
                    <p class="welcome-wizard__copy">{{ __('views.wizard.welcome_text') }}</p>
                @endif
                <button class="welcome-wizard__action welcome-wizard__action--inline" type="button" onclick="nextWizardStep()">
                    {{ __('views.wizard.start') }}
                    <i class="fas fa-arrow-right" aria-hidden="true"></i>
                </button>
            </section>

            {{-- 2. Tu equipo (solo si hay equipos que elegir, C1.1) --}}
            @if($favoriteTeamAvailable)
            <section class="wizard-step" data-step="2" aria-hidden="true" hidden>
                <div class="welcome-wizard__icon" aria-hidden="true"><i class="fas fa-shield-halved"></i></div>
                <p class="welcome-wizard__eyebrow">{{ __('views.wizard.favorite_team_label') }}</p>
                <h2>{{ __('views.wizard.favorite_team_title') }}</h2>
                <p class="welcome-wizard__copy">{{ __('views.wizard.favorite_team_text') }}</p>

                <div id="wizardFavoriteDone" class="welcome-wizard__done" @unless($hasFavoriteTeam) hidden @endunless>
                    <i class="fas fa-circle-check" aria-hidden="true"></i>
                    <span>{{ __('views.wizard.favorite_team_done') }}</span>
                </div>

                <form id="wizardFavoriteForm" class="welcome-wizard__form" @if($hasFavoriteTeam) hidden @endif novalidate>
                    <label class="welcome-wizard__field">
                        <span>{{ __('views.wizard.competition_label') }}</span>
                        <select id="wizardCompetition" class="welcome-wizard__select">
                            <option value="">{{ __('views.wizard.competition_placeholder') }}</option>
                            @foreach($competitions as $competition)
                                <option value="{{ data_get($competition, 'id') }}">{{ data_get($competition, 'name') }}</option>
                            @endforeach
                            @if($hasNationalTeams)
                                <option value="national">{{ __('views.wizard.national_teams_option') }}</option>
                            @endif
                        </select>
                    </label>

                    <label class="welcome-wizard__field">
                        <span>{{ __('views.wizard.team_label') }}</span>
                        <select id="wizardTeam" class="welcome-wizard__select" disabled>
                            <option value="">{{ __('views.wizard.team_placeholder') }}</option>
                        </select>
                    </label>

                    <p id="wizardFavoriteMessage" class="welcome-wizard__form-message" role="status" aria-live="polite"></p>

                    <button id="wizardFavoriteSave" class="welcome-wizard__action" type="submit" disabled>
                        <i class="fas fa-check" aria-hidden="true"></i>
                        <span>{{ __('views.wizard.save_favorite_team') }}</span>
                    </button>
                </form>

                <div id="wizardFavoriteContinue" @unless($hasFavoriteTeam) hidden @endunless>
                    <button class="welcome-wizard__action" type="button" onclick="nextWizardStep()">
                        {{ __('views.wizard.continue') }}
                        <i class="fas fa-arrow-right" aria-hidden="true"></i>
                    </button>
                </div>

                <button id="wizardFavoriteSkip" class="welcome-wizard__skip-step" type="button" onclick="nextWizardStep()" @if($hasFavoriteTeam) hidden @endif>{{ __('views.wizard.skip_step') }}</button>
            </section>
            @endif

            {{-- 3. Grupo publico / Champions --}}
            <section class="wizard-step" data-step="3" aria-hidden="true" hidden>
                <div class="welcome-wizard__icon welcome-wizard__icon--champions" aria-hidden="true"><i class="fas fa-trophy"></i></div>
                <p class="welcome-wizard__eyebrow">
                    {{ $isChampions ? __('views.wizard.champions_label') : __('views.wizard.public_group_label') }}
                </p>
                <h2>{{ $isChampions ? __('views.wizard.join_champions_title') : __('views.wizard.join_public_title') }}</h2>
                <p class="welcome-wizard__copy">{{ __('views.wizard.join_public_text') }}</p>

                @if($featuredGroup)
                    <div class="welcome-wizard__group">
                        <strong>{{ $featuredGroup->name }}</strong>
                        <span><i class="fas fa-users" aria-hidden="true"></i> {{ trans_choice('views.groups.members_count_label', (int) $featuredGroup->users_count, ['count' => (int) $featuredGroup->users_count]) }}</span>
                    </div>

                    @if($isFeaturedGroupMember)
                        <div class="welcome-wizard__done">
                            <i class="fas fa-circle-check" aria-hidden="true"></i>
                            <span>{{ __('views.wizard.already_joined') }}</span>
                        </div>
                        <button class="welcome-wizard__action" type="button" onclick="nextWizardStep()">
                            {{ __('views.wizard.continue') }}
                            <i class="fas fa-arrow-right" aria-hidden="true"></i>
                        </button>
                        <a class="welcome-wizard__skip-step" href="{{ route('groups.show', $featuredGroup) }}" onclick="closeWizardForNavigation()">{{ __('views.wizard.open_public_group') }}</a>
                    @else
                        <form action="{{ route('groups.join') }}" method="POST" onsubmit="closeWizardForNavigation()">
                            @csrf
                            <input type="hidden" name="code" value="{{ $featuredGroup->code }}">
                            <input type="hidden" name="onboarding_continue" value="1">
                            <button class="welcome-wizard__action" type="submit">
                                <i class="fas fa-user-plus" aria-hidden="true"></i>
                                {{ __('views.wizard.join_public_action') }}
                            </button>
                        </form>
                        <button class="welcome-wizard__skip-step" type="button" onclick="nextWizardStep()">{{ __('views.wizard.continue_without_joining') }}</button>
                    @endif
                @else
                    <p class="welcome-wizard__notice">{{ __('views.wizard.public_group_unavailable') }}</p>
                    <button class="welcome-wizard__action" type="button" onclick="nextWizardStep()">
                        {{ __('views.wizard.continue') }}
                        <i class="fas fa-arrow-right" aria-hidden="true"></i>
                    </button>
                @endif
            </section>

            {{-- 4. Crear grupo + invitar --}}
            <section class="wizard-step" data-step="4" aria-hidden="true" hidden>
                <div class="welcome-wizard__icon" aria-hidden="true"><i class="fas fa-user-group"></i></div>
                <p class="welcome-wizard__eyebrow">{{ __('views.wizard.step') }} {{ $visiblePosition(4) }}</p>
                <h2>{{ __('views.wizard.create_own_group_title') }}</h2>
                <p class="welcome-wizard__copy">{{ __('views.wizard.create_own_group_text') }}</p>

                @if($hasOwnGroup)
                    <div class="welcome-wizard__done">
                        <i class="fas fa-circle-check" aria-hidden="true"></i>
                        <span>{{ __('views.wizard.own_group_done') }}</span>
                    </div>
                    <button class="welcome-wizard__action" type="button" onclick="nextWizardStep()">
                        {{ __('views.wizard.continue') }}
                        <i class="fas fa-arrow-right" aria-hidden="true"></i>
                    </button>
                    <a class="welcome-wizard__skip-step" href="{{ route('groups.create', ['category' => 'official', 'onboarding' => 'invite']) }}" onclick="closeWizardForNavigation()">{{ __('views.wizard.create_another_group') }}</a>
                @else
                    <a class="welcome-wizard__action" href="{{ route('groups.create', ['category' => 'official', 'onboarding' => 'invite']) }}" onclick="closeWizardForNavigation()">
                        <i class="fas fa-plus" aria-hidden="true"></i>
                        {{ __('views.wizard.create_own_group_action') }}
                    </a>
                    <button class="welcome-wizard__skip-step" type="button" onclick="nextWizardStep()">{{ __('views.wizard.continue_without_creating') }}</button>
                @endif
            </section>

            {{-- 5. Primera prediccion --}}
            <section class="wizard-step" data-step="5" aria-hidden="true" hidden>
                <div class="welcome-wizard__icon" aria-hidden="true"><i class="fas fa-bullseye"></i></div>
                <p class="welcome-wizard__eyebrow">{{ __('views.wizard.first_prediction_label') }}</p>
                <h2>{{ __('views.wizard.first_prediction_title') }}</h2>

                @if($firstPrediction)
                    <p class="welcome-wizard__copy">{{ $inviteGroup ? __('views.wizard.first_prediction_invite_text') : __('views.wizard.first_prediction_text') }}</p>
                    <div class="welcome-wizard__group">
                        <strong>{{ $firstPrediction['title'] ?? '' }}</strong>
                        <span><i class="fas fa-users" aria-hidden="true"></i> {{ $firstPrediction['group_name'] ?? '' }}</span>
                        @if($predictionClosesAt)
                            <span>
                                <i class="fas fa-clock" aria-hidden="true"></i>
                                {{ __('views.wizard.closes') }}
                                <time datetime="{{ $predictionClosesAt->toIso8601String() }}">{{ $predictionClosesAt->diffForHumans() }}</time>
                            </span>
                        @endif
                    </div>
                    <a class="welcome-wizard__action" href="{{ $firstPrediction['url'] ?? '#' }}" onclick="completeWizardAndGoTo(event, this.href)">
                        <i class="fas fa-bullseye" aria-hidden="true"></i>
                        {{ __('views.wizard.answer_now') }}
                    </a>
                    <button class="welcome-wizard__skip-step" type="button" onclick="completeWizard()">{{ __('views.wizard.finish') }}</button>
                @elseif($inviteGroup)
                    {{-- Invitado sin preguntas abiertas: lo llevamos a su grupo --}}
                    <p class="welcome-wizard__notice">{{ __('views.wizard.no_open_questions_invite', ['group' => $inviteGroup['name'] ?? '']) }}</p>
                    <a class="welcome-wizard__action" href="{{ route('groups.show', $inviteGroup['id']) }}" onclick="completeWizardAndGoTo(event, this.href)">
                        <i class="fas fa-users" aria-hidden="true"></i>
                        {{ __('views.wizard.go_to_invite_group', ['group' => $inviteGroup['name'] ?? '']) }}
                    </a>
                    <button class="welcome-wizard__skip-step" type="button" onclick="completeWizard()">{{ __('views.wizard.finish') }}</button>
                @else
                    <p class="welcome-wizard__notice">{{ __('views.wizard.no_open_questions') }}</p>
                    <a class="welcome-wizard__action welcome-wizard__action--secondary" href="{{ route('matches.calendar') }}" onclick="completeWizardAndGoTo(event, this.href)">
                        <i class="fas fa-calendar-days" aria-hidden="true"></i>
                        {{ __('views.wizard.view_calendar') }}
                    </a>
                    <button class="welcome-wizard__action" type="button" onclick="completeWizard()">
                        <i class="fas fa-flag-checkered" aria-hidden="true"></i>
                        {{ __('views.wizard.finish') }}
                    </button>
                @endif
            </section>
        </div>
    </main>

    <footer class="welcome-wizard__footer">
        <button id="wizardPrevious" class="welcome-wizard__nav" type="button" onclick="previousWizardStep()" aria-label="{{ __('views.wizard.previous_step') }}" title="{{ __('views.wizard.previous_step') }}">
            <i class="fas fa-arrow-left" aria-hidden="true"></i>
        </button>
        <span class="welcome-wizard__counter"><span id="currentStep">{{ $visiblePosition($initialStep) }}</span><span> / {{ count($visibleSteps) }}</span></span>
        <button id="wizardNext" class="welcome-wizard__nav welcome-wizard__nav--primary" type="button" onclick="nextWizardStep()" aria-label="{{ __('views.wizard.next_step') }}" title="{{ __('views.wizard.next_step') }}">
            <i class="fas fa-arrow-right" aria-hidden="true"></i>
        </button>
    </footer>
</div>

<style>
    .welcome-wizard {
        --wizard-text: #f1fff8;
        --wizard-muted: #c1e6d9;
        --wizard-border: rgb(214 255 240 / 22%);
        --wizard-accent: #00deb0;
        --wizard-tint: rgb(0 222 176 / 12%);
        position: fixed;
        inset: 0;
        z-index: 9999;
        display: none;
        flex-direction: column;
        overflow: auto;
        isolation: isolate;
        padding: max(20px, env(safe-area-inset-top)) max(20px, env(safe-area-inset-right)) max(20px, env(safe-area-inset-bottom)) max(20px, env(safe-area-inset-left));
        color: var(--wizard-text);
        background-color: #062d27;
        background-image: linear-gradient(125deg, #062d27 0%, #0b493b 54%, #07332d 100%);
    }

    .welcome-wizard::before {
        position: absolute;
        inset: 0;
        z-index: -1;
        pointer-events: none;
        content: '';
        opacity: 0.4;
        background-image:
            linear-gradient(90deg, transparent calc(50% - 1px), rgb(215 255 238 / 18%) 50%, transparent calc(50% + 1px)),
            linear-gradient(0deg, transparent calc(50% - 1px), rgb(215 255 238 / 14%) 50%, transparent calc(50% + 1px)),
            radial-gradient(ellipse at center, transparent 0 118px, rgb(215 255 238 / 15%) 119px 120px, transparent 121px);
        background-size: 100% 100%;
    }

    .welcome-wizard__topbar,
    .welcome-wizard__footer {
        position: relative;
        z-index: 1;
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
        align-items: center;
        width: min(100%, 1180px);
        margin: 0 auto;
    }

    .welcome-wizard__topbar {
        min-height: 76px;
        padding: 0 0 18px;
        border-bottom: 1px solid var(--wizard-border);
    }

    .welcome-wizard__brand {
        display: inline-flex;
        align-items: center;
        gap: 12px;
        font-size: 15px;
        font-weight: 750;
    }

    .welcome-wizard__brand small {
        display: block;
        margin-top: 3px;
        color: var(--wizard-muted);
        font-size: 11px;
        font-weight: 500;
    }

    .welcome-wizard__brand-mark {
        display: grid;
        place-items: center;
        width: 42px;
        height: 42px;
        color: #063d31;
        background: var(--wizard-accent);
        border-radius: 12px;
        font-size: 19px;
    }

    .welcome-wizard__progress {
        display: flex;
        justify-content: center;
        gap: 8px;
        padding: 0 20px;
    }

    .welcome-wizard__close,
    .welcome-wizard__nav {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 42px;
        height: 42px;
        color: var(--wizard-text);
        background: rgb(255 255 255 / 8%);
        border: 1px solid var(--wizard-border);
        border-radius: 10px;
        cursor: pointer;
    }

    .welcome-wizard__close {
        justify-self: end;
    }

    .wizard-dot {
        width: 48px;
        height: 5px;
        padding: 0;
        background: rgb(255 255 255 / 22%);
        border: 0;
        border-radius: 3px;
        cursor: pointer;
        transition: background-color 200ms ease, transform 200ms ease;
    }

    .wizard-dot.active {
        background: var(--wizard-accent);
        transform: scaleY(1.35);
    }

    .welcome-wizard__stage {
        position: relative;
        z-index: 1;
        display: flex;
        flex: 1;
        align-items: center;
        width: min(100%, 1180px);
        margin: 0 auto;
    }

    .welcome-wizard__content {
        display: flex;
        width: 100%;
        align-items: center;
        min-height: 440px;
        padding: 48px 24px;
        text-align: center;
    }

    .wizard-step {
        width: min(100%, 680px);
        margin: 0 auto;
        animation: wizard-enter-forward 520ms cubic-bezier(0.2, 0.75, 0.25, 1) both;
    }

    .welcome-wizard[data-direction='backward'] .wizard-step {
        animation-name: wizard-enter-backward;
    }

    .wizard-step[hidden] {
        display: none;
    }

    .welcome-wizard__icon {
        display: grid;
        place-items: center;
        width: 76px;
        height: 76px;
        margin: 0 auto 24px;
        color: #063d31;
        background: linear-gradient(145deg, #53f2c8, var(--wizard-accent));
        border: 1px solid rgb(255 255 255 / 34%);
        border-radius: 22px;
        box-shadow: 0 14px 40px rgb(0 222 176 / 24%);
        font-size: 31px;
        animation: wizard-icon-pop 520ms cubic-bezier(0.2, 0.75, 0.25, 1) both;
    }

    .welcome-wizard__eyebrow {
        margin: 0 0 8px;
        color: var(--wizard-accent);
        font-size: 11px;
        font-weight: 750;
        text-transform: uppercase;
    }

    .welcome-wizard h2 {
        margin: 0 0 12px;
        color: var(--wizard-text);
        font-size: 32px;
        line-height: 1.2;
    }

    .welcome-wizard__copy,
    .welcome-wizard__notice {
        margin: 0 auto 20px;
        color: var(--wizard-muted);
        max-width: 580px;
        font-size: 16px;
        line-height: 1.7;
    }

    .welcome-wizard__group {
        display: flex;
        flex-direction: column;
        gap: 8px;
        margin: 0 0 16px;
        padding: 14px;
        text-align: left;
        background: rgb(0 222 176 / 10%);
        border: 1px solid var(--wizard-border);
        border-left: 4px solid var(--wizard-accent);
        border-radius: 10px;
    }

    .welcome-wizard__group strong {
        overflow-wrap: anywhere;
        font-size: 15px;
    }

    .welcome-wizard__group span {
        color: var(--wizard-muted);
        font-size: 12px;
    }

    .welcome-wizard__action {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 9px;
        box-sizing: border-box;
        width: 100%;
        min-height: 46px;
        padding: 11px 16px;
        color: #063d31;
        background: linear-gradient(115deg, #53f2c8, var(--wizard-accent));
        border: 1px solid var(--wizard-accent);
        border-radius: 9px;
        font: inherit;
        font-size: 14px;
        font-weight: 700;
        text-decoration: none;
        cursor: pointer;
        transition: transform 180ms ease, box-shadow 180ms ease;
    }

    .welcome-wizard__action:hover {
        transform: translateY(-2px);
        box-shadow: 0 9px 24px rgb(0 222 176 / 22%);
    }

    .welcome-wizard__action:focus-visible,
    .welcome-wizard__skip-step:focus-visible,
    .welcome-wizard__close:focus-visible,
    .welcome-wizard__nav:focus-visible,
    .wizard-dot:focus-visible {
        outline: 3px solid #84c4e3;
        outline-offset: 3px;
    }

    .welcome-wizard__skip-step {
        margin-top: 14px;
        padding: 8px;
        color: var(--wizard-muted);
        background: transparent;
        border: 0;
        font: inherit;
        font-size: 13px;
        text-decoration: underline;
        cursor: pointer;
    }

    .welcome-wizard__footer {
        min-height: 76px;
        gap: 14px;
        padding: 18px 0 0;
        border-top: 1px solid var(--wizard-border);
    }

    .welcome-wizard__counter {
        justify-self: center;
        color: var(--wizard-muted);
        font-size: 14px;
        font-variant-numeric: tabular-nums;
    }

    .welcome-wizard__nav--primary {
        justify-self: end;
        color: #063d31;
        background: var(--wizard-accent);
        border-color: var(--wizard-accent);
    }

    .welcome-wizard__nav:disabled {
        opacity: 0.45;
        cursor: default;
    }

    @keyframes wizard-enter-forward {
        from { opacity: 0; transform: translateX(46px) scale(0.97); filter: blur(4px); }
        to { opacity: 1; transform: translateX(0) scale(1); filter: blur(0); }
    }

    @keyframes wizard-enter-backward {
        from { opacity: 0; transform: translateX(-46px) scale(0.97); filter: blur(4px); }
        to { opacity: 1; transform: translateX(0) scale(1); filter: blur(0); }
    }

    @keyframes wizard-icon-pop {
        from { opacity: 0; transform: scale(0.65) rotate(-12deg); }
        to { opacity: 1; transform: scale(1) rotate(0); }
    }

    @media (max-width: 640px) {
        .welcome-wizard__topbar,
        .welcome-wizard__footer {
            grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
        }

        .welcome-wizard__topbar {
            min-height: 62px;
            padding-bottom: 12px;
        }

        .welcome-wizard__brand {
            gap: 8px;
            font-size: 13px;
        }

        .welcome-wizard__brand-mark {
            width: 36px;
            height: 36px;
            border-radius: 10px;
        }

        .welcome-wizard__brand small {
            display: none;
        }

        .welcome-wizard__progress {
            gap: 5px;
            padding: 0 8px;
        }

        .wizard-dot {
            width: 22px;
        }

        .welcome-wizard__close,
        .welcome-wizard__nav {
            width: 38px;
            height: 38px;
        }

        .welcome-wizard__content {
            min-height: 380px;
            padding: 36px 8px;
        }

        .welcome-wizard h2 {
            font-size: 26px;
        }

        .welcome-wizard__copy {
            font-size: 14px;
        }

        .welcome-wizard__footer {
            min-height: 60px;
            padding-top: 12px;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .wizard-step,
        .welcome-wizard__icon,
        .wizard-dot,
        .welcome-wizard__action {
            animation: none;
            transition: none;
        }
    }

    /* ---- Paso 2 (equipo), estados "hecho" y paso 5 ---- */
    .welcome-wizard__action--inline {
        width: auto;
        min-width: 200px;
    }

    .welcome-wizard__action--secondary {
        margin-bottom: 10px;
        color: var(--wizard-text);
        background: rgb(255 255 255 / 8%);
        border-color: var(--wizard-border);
    }

    .welcome-wizard__action--secondary:hover {
        box-shadow: none;
        background: rgb(255 255 255 / 14%);
    }

    .welcome-wizard__action:disabled {
        opacity: 0.55;
        transform: none;
        box-shadow: none;
        cursor: not-allowed;
    }

    .welcome-wizard__action[aria-busy='true'] {
        cursor: wait;
    }

    .welcome-wizard__done {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 9px;
        margin: 0 0 16px;
        padding: 10px 14px;
        color: var(--wizard-text);
        background: rgb(0 222 176 / 12%);
        border: 1px solid rgb(0 222 176 / 40%);
        border-radius: 999px;
        font-size: 14px;
        font-weight: 650;
    }

    .welcome-wizard__done[hidden],
    .welcome-wizard__form[hidden],
    .welcome-wizard [hidden] {
        display: none;
    }

    .welcome-wizard__done i {
        color: var(--wizard-accent);
        font-size: 17px;
    }

    .welcome-wizard__form {
        display: flex;
        flex-direction: column;
        gap: 12px;
        margin: 0 0 4px;
        text-align: left;
    }

    .welcome-wizard__field {
        display: flex;
        flex-direction: column;
        gap: 6px;
        color: var(--wizard-muted);
        font-size: 12px;
        font-weight: 650;
    }

    .welcome-wizard__select {
        box-sizing: border-box;
        width: 100%;
        min-height: 46px;
        padding: 10px 12px;
        color: var(--wizard-text);
        background-color: rgb(255 255 255 / 8%);
        border: 1px solid var(--wizard-border);
        border-radius: 10px;
        font: inherit;
        font-size: 15px;
    }

    .welcome-wizard__select:focus-visible {
        outline: 3px solid #84c4e3;
        outline-offset: 2px;
    }

    .welcome-wizard__select:disabled {
        opacity: 0.55;
    }

    .welcome-wizard__select option {
        color: #063d31;
        background: #fff;
    }

    .welcome-wizard__form-message {
        min-height: 18px;
        margin: 0;
        color: var(--wizard-muted);
        font-size: 13px;
    }

    .welcome-wizard__form-message.is-error {
        color: #ffb4a8;
    }

    .welcome-wizard__group time {
        font-weight: 650;
    }

    .welcome-wizard__skip-step {
        display: inline-block;
    }

    .welcome-wizard__brand {
        min-width: 0;
        white-space: nowrap;
    }

    .welcome-wizard__brand-mark {
        flex-shrink: 0;
    }

    /* En pantallas estrechas el texto partia en dos lineas: se deja solo el logo */
    @media (max-width: 400px) {
        .welcome-wizard__brand-text {
            position: absolute;
            width: 1px;
            height: 1px;
            overflow: hidden;
            clip: rect(0 0 0 0);
            white-space: nowrap;
        }
    }

    @media (max-width: 380px) {
        .welcome-wizard {
            padding-right: max(14px, env(safe-area-inset-right));
            padding-left: max(14px, env(safe-area-inset-left));
        }

        .wizard-dot {
            width: 16px;
        }

        .welcome-wizard__content {
            padding: 28px 0;
        }

        .welcome-wizard h2 {
            font-size: 23px;
        }

        .welcome-wizard__icon {
            width: 64px;
            height: 64px;
            margin-bottom: 18px;
            font-size: 26px;
        }
    }
</style>

<script>
    (function () {
        'use strict';

        const config = @json($wizardConfig);
        const wizardElement = document.getElementById('welcomeWizard');
        if (!wizardElement) {
            return;
        }

        const totalWizardSteps = config.totalSteps; // numeracion fija de C1 (para los PATCH)
        const visibleSteps = Array.isArray(config.visibleSteps) && config.visibleSteps.length
            ? config.visibleSteps.map(Number)
            : Array.from({ length: totalWizardSteps }, (_, index) => index + 1);
        const firstVisibleStep = visibleSteps[0];
        const lastVisibleStep = visibleSteps[visibleSteps.length - 1];

        // Paso visible mas cercano en la direccion indicada (salta los no disponibles, p. ej. el 2)
        function resolveVisibleStep(step, direction = 1) {
            const target = Math.min(Math.max(Number(step) || firstVisibleStep, firstVisibleStep), lastVisibleStep);
            if (visibleSteps.includes(target)) {
                return target;
            }
            const candidates = direction >= 0
                ? visibleSteps.filter((visible) => visible > target)
                : visibleSteps.filter((visible) => visible < target).reverse();
            return candidates[0] ?? (direction >= 0 ? lastVisibleStep : firstVisibleStep);
        }
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        let currentWizardStep = config.step;

        /* ---------- Sincronizacion con el servidor (PATCH /onboarding) ---------- */
        // No bloquea la UI: si falla, reintenta en silencio con espera creciente.
        // Solo se reintenta el ultimo estado pendiente.
        let pendingPayload = null;
        let retryTimer = null;
        let retryAttempt = 0;
        const maxRetries = 4;

        function sendOnboarding(payload, { keepalive = false } = {}) {
            return fetch(config.updateUrl, {
                method: 'PATCH',
                credentials: 'same-origin',
                keepalive,
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(payload),
            }).then((response) => {
                if (!response.ok) {
                    throw new Error('onboarding ' + response.status);
                }
                return response.json();
            });
        }

        function syncOnboarding(payload, options = {}) {
            pendingPayload = payload;
            retryAttempt = 0;
            clearTimeout(retryTimer);
            return flushOnboarding(options);
        }

        function flushOnboarding(options = {}) {
            const payload = pendingPayload;
            if (!payload) {
                return Promise.resolve();
            }

            return sendOnboarding(payload, options)
                .then(() => {
                    if (pendingPayload === payload) {
                        pendingPayload = null;
                    }
                })
                .catch(() => {
                    if (pendingPayload !== payload || retryAttempt >= maxRetries) {
                        return;
                    }
                    retryAttempt += 1;
                    retryTimer = setTimeout(() => flushOnboarding(), 1500 * retryAttempt);
                });
        }

        /* ---------- Navegacion ---------- */
        function updateWizardDisplay() {
            wizardElement.querySelectorAll('.wizard-step').forEach((stepElement) => {
                const isActive = Number(stepElement.dataset.step) === currentWizardStep;
                stepElement.hidden = !isActive;
                stepElement.setAttribute('aria-hidden', String(!isActive));
            });

            wizardElement.querySelectorAll('.wizard-dot').forEach((dot) => {
                const isActive = Number(dot.dataset.step) === currentWizardStep;
                dot.classList.toggle('active', isActive);
                if (isActive) {
                    dot.setAttribute('aria-current', 'step');
                } else {
                    dot.removeAttribute('aria-current');
                }
            });

            document.getElementById('currentStep').textContent = visibleSteps.indexOf(currentWizardStep) + 1;
            document.getElementById('wizardPrevious').disabled = currentWizardStep === firstVisibleStep;
        }

        function goToWizardStep(step, { persist = true } = {}) {
            const nextStep = resolveVisibleStep(step, Number(step) >= currentWizardStep ? 1 : -1);
            wizardElement.dataset.direction = nextStep >= currentWizardStep ? 'forward' : 'backward';
            const changed = nextStep !== currentWizardStep;
            currentWizardStep = nextStep;
            updateWizardDisplay();

            if (persist && changed) {
                syncOnboarding({ step: currentWizardStep });
            }
        }

        function nextWizardStep() {
            const following = visibleSteps.find((visible) => visible > currentWizardStep);
            if (following) {
                goToWizardStep(following);
                return;
            }

            completeWizard();
        }

        function previousWizardStep() {
            const previous = [...visibleSteps].reverse().find((visible) => visible < currentWizardStep);
            if (previous) {
                goToWizardStep(previous);
            }
        }

        function hideWizard() {
            wizardElement.style.display = 'none';
            wizardElement.setAttribute('aria-hidden', 'true');
            document.body.classList.remove('onboarding-open');
        }

        function openWizard(step = 1) {
            wizardElement.style.display = 'flex';
            wizardElement.setAttribute('aria-hidden', 'false');
            document.body.classList.add('onboarding-open');
            goToWizardStep(step, { persist: false });
        }

        // "Mas tarde" / cerrar
        function closeWizard() {
            hideWizard();
            syncOnboarding({ action: 'dismiss' }, { keepalive: true });
        }

        // Navegar a una accion del wizard (unirse, crear grupo) sin descartarlo:
        // el servidor avanza el paso y el wizard reaparece al volver al home.
        function closeWizardForNavigation() {
            hideWizard();
        }

        // Terminar el paso 5
        function completeWizard() {
            hideWizard();
            syncOnboarding({ step: totalWizardSteps, action: 'complete' }, { keepalive: true });
        }

        function completeWizardAndGoTo(event, url) {
            if (event) {
                event.preventDefault();
            }
            hideWizard();
            const done = syncOnboarding({ step: totalWizardSteps, action: 'complete' }, { keepalive: true });
            // keepalive garantiza el envio aunque se cambie de pagina; se espera un poco como mucho.
            Promise.race([done, new Promise((resolve) => setTimeout(resolve, 600))])
                .finally(() => { window.location.href = url; });
        }

        /* ---------- Paso 2: equipo favorito ---------- */
        const favoriteForm = document.getElementById('wizardFavoriteForm');
        const competitionSelect = document.getElementById('wizardCompetition');
        const teamSelect = document.getElementById('wizardTeam');
        const saveButton = document.getElementById('wizardFavoriteSave');
        const favoriteMessage = document.getElementById('wizardFavoriteMessage');
        let teamsRequest = 0;

        function setFavoriteMessage(text, isError = false) {
            if (!favoriteMessage) return;
            favoriteMessage.textContent = text || '';
            favoriteMessage.classList.toggle('is-error', Boolean(isError));
        }

        function resetTeamSelect(placeholder) {
            teamSelect.innerHTML = '';
            const option = document.createElement('option');
            option.value = '';
            option.textContent = placeholder;
            teamSelect.appendChild(option);
            teamSelect.disabled = true;
            saveButton.disabled = true;
        }

        function loadTeams(competitionValue) {
            const requestId = ++teamsRequest;
            setFavoriteMessage('');

            if (!competitionValue) {
                resetTeamSelect(config.i18n.teamPlaceholder);
                return;
            }

            resetTeamSelect(config.i18n.loadingTeams);
            const url = competitionValue === 'national'
                ? config.nationalTeamsUrl
                : config.clubsUrlTemplate.replace('__COMPETITION__', encodeURIComponent(competitionValue));

            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then((response) => {
                    if (!response.ok) throw new Error('teams ' + response.status);
                    return response.json();
                })
                .then((teams) => {
                    if (requestId !== teamsRequest) return;
                    const list = Array.isArray(teams) ? teams : [];
                    resetTeamSelect(list.length ? config.i18n.teamPlaceholder : config.i18n.noTeams);
                    list.forEach((team) => {
                        const option = document.createElement('option');
                        option.value = team.id;
                        option.textContent = team.name;
                        teamSelect.appendChild(option);
                    });
                    teamSelect.disabled = list.length === 0;
                })
                .catch(() => {
                    if (requestId !== teamsRequest) return;
                    resetTeamSelect(config.i18n.teamPlaceholder);
                    setFavoriteMessage(config.i18n.teamsLoadError, true);
                });
        }

        function showFavoriteDone() {
            favoriteForm.hidden = true;
            document.getElementById('wizardFavoriteDone').hidden = false;
            document.getElementById('wizardFavoriteContinue').hidden = false;
            document.getElementById('wizardFavoriteSkip').hidden = true;
        }

        if (favoriteForm && competitionSelect && teamSelect && saveButton) {
            competitionSelect.addEventListener('change', () => loadTeams(competitionSelect.value));
            teamSelect.addEventListener('change', () => {
                saveButton.disabled = !teamSelect.value;
                setFavoriteMessage('');
            });

            favoriteForm.addEventListener('submit', (event) => {
                event.preventDefault();
                if (!teamSelect.value || saveButton.disabled) return;

                const isNational = competitionSelect.value === 'national';
                const payload = isNational
                    ? { favorite_national_team_id: Number(teamSelect.value) }
                    : { favorite_competition_id: Number(competitionSelect.value), favorite_club_id: Number(teamSelect.value) };

                const label = saveButton.querySelector('span');
                saveButton.disabled = true;
                saveButton.setAttribute('aria-busy', 'true');
                if (label) label.textContent = config.i18n.saving;
                setFavoriteMessage('');

                fetch(config.favoriteTeamUrl, {
                    method: 'PATCH',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify(payload),
                })
                    .then((response) => {
                        if (!response.ok) throw new Error('favorite-team ' + response.status);
                        return response.json();
                    })
                    .then(() => {
                        showFavoriteDone();
                        // El servidor ya deja el paso en 3 como minimo; avanzamos sin otro PATCH redundante.
                        if (currentWizardStep === 2) {
                            wizardElement.dataset.direction = 'forward';
                            currentWizardStep = 3;
                            updateWizardDisplay();
                        }
                    })
                    .catch(() => {
                        saveButton.disabled = !teamSelect.value;
                        setFavoriteMessage(config.i18n.favoriteTeamError, true);
                    })
                    .finally(() => {
                        saveButton.removeAttribute('aria-busy');
                        if (label) label.textContent = config.i18n.saveFavoriteTeam;
                    });
            });
        }

        /* ---------- API global usada por los onclick ---------- */
        window.goToWizardStep = goToWizardStep;
        window.nextWizardStep = nextWizardStep;
        window.previousWizardStep = previousWizardStep;
        window.openWizard = openWizard;
        window.closeWizard = closeWizard;
        window.closeWizardForNavigation = closeWizardForNavigation;
        window.completeWizard = completeWizard;
        window.completeWizardAndGoTo = completeWizardAndGoTo;
        window.closeWizardAndGoTo = function (url) {
            closeWizard();
            window.location.href = url;
        };

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && wizardElement.style.display === 'flex') {
                closeWizard();
            }
        });

        if (config.show) {
            if (document.readyState === 'complete') {
                openWizard(config.step);
            } else {
                window.addEventListener('load', () => openWizard(config.step));
            }
        }
    })();
</script>

<style>
    body.onboarding-open {
        overflow: hidden;
    }
</style>
