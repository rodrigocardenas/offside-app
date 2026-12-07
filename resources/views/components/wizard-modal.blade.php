@props([
    'featuredGroup' => null,
    'groupsCount' => 0,
])

@php
    $currentUser = auth()->user();
    $isDark = ($currentUser->theme_mode ?? 'light') === 'dark';
    $isFeaturedGroupMember = $featuredGroup && $currentUser->groups->contains($featuredGroup->id);
@endphp

<div
    id="welcomeWizard"
    class="welcome-wizard {{ $isDark ? 'welcome-wizard--dark' : '' }}"
    data-groups-count="{{ $groupsCount }}"
    data-user-id="{{ $currentUser->id }}"
    data-continue-onboarding="{{ session('continue_onboarding') ? 'true' : 'false' }}"
    role="dialog"
    aria-modal="true"
    aria-labelledby="welcomeWizardTitle"
>
    <section class="welcome-wizard__dialog">
        <button class="welcome-wizard__close" type="button" onclick="closeWizard()" aria-label="{{ __('views.wizard.close') }}" title="{{ __('views.wizard.close') }}">
            <i class="fas fa-times" aria-hidden="true"></i>
        </button>

        <div class="welcome-wizard__progress" aria-label="{{ __('views.wizard.step') }}">
            @for($step = 1; $step <= 3; $step++)
                <button class="wizard-dot {{ $step === 1 ? 'active' : '' }}" type="button" data-step="{{ $step }}" onclick="goToWizardStep({{ $step }})" aria-label="{{ __('views.wizard.step') }} {{ $step }}"></button>
            @endfor
        </div>

        <div class="welcome-wizard__content">
            <section class="wizard-step" data-step="1" aria-hidden="false">
                <div class="welcome-wizard__icon" aria-hidden="true"><i class="fas fa-futbol"></i></div>
                <p class="welcome-wizard__eyebrow">Offside Club</p>
                <h2 id="welcomeWizardTitle">{{ __('views.wizard.welcome') }}</h2>
                <p class="welcome-wizard__copy">{{ __('views.wizard.welcome_text') }}</p>
            </section>

            <section class="wizard-step" data-step="2" aria-hidden="true" hidden>
                <div class="welcome-wizard__icon welcome-wizard__icon--champions" aria-hidden="true"><i class="fas fa-trophy"></i></div>
                <p class="welcome-wizard__eyebrow">
                    {{ $featuredGroup?->competition?->type === 'champions' ? __('views.wizard.champions_label') : __('views.wizard.public_group_label') }}
                </p>
                <h2>{{ $featuredGroup?->competition?->type === 'champions' ? __('views.wizard.join_champions_title') : __('views.wizard.join_public_title') }}</h2>
                <p class="welcome-wizard__copy">{{ __('views.wizard.join_public_text') }}</p>

                @if($featuredGroup)
                    <div class="welcome-wizard__group">
                        <strong>{{ $featuredGroup->name }}</strong>
                        <span><i class="fas fa-users" aria-hidden="true"></i> {{ $featuredGroup->users_count }} {{ __('views.groups.members') }}</span>
                    </div>

                    @if($isFeaturedGroupMember)
                        <a class="welcome-wizard__action" href="{{ route('groups.show', $featuredGroup) }}">
                            <i class="fas fa-arrow-right" aria-hidden="true"></i>
                            {{ __('views.wizard.open_public_group') }}
                        </a>
                    @else
                        <form action="{{ route('groups.join') }}" method="POST">
                            @csrf
                            <input type="hidden" name="code" value="{{ $featuredGroup->code }}">
                            <input type="hidden" name="onboarding_continue" value="1">
                            <button class="welcome-wizard__action" type="submit">
                                <i class="fas fa-user-plus" aria-hidden="true"></i>
                                {{ __('views.wizard.join_public_action') }}
                            </button>
                        </form>
                    @endif
                @else
                    <p class="welcome-wizard__notice">{{ __('views.wizard.public_group_unavailable') }}</p>
                @endif

                <button class="welcome-wizard__skip-step" type="button" onclick="nextWizardStep()">{{ __('views.wizard.continue_without_joining') }}</button>
            </section>

            <section class="wizard-step" data-step="3" aria-hidden="true" hidden>
                <div class="welcome-wizard__icon" aria-hidden="true"><i class="fas fa-user-group"></i></div>
                <p class="welcome-wizard__eyebrow">{{ __('views.wizard.step') }} 3</p>
                <h2>{{ __('views.wizard.create_own_group_title') }}</h2>
                <p class="welcome-wizard__copy">{{ __('views.wizard.create_own_group_text') }}</p>
                <a class="welcome-wizard__action" href="{{ route('groups.create', ['category' => 'amateur', 'onboarding' => 'invite']) }}" onclick="closeWizardForNavigation()">
                    <i class="fas fa-plus" aria-hidden="true"></i>
                    {{ __('views.wizard.create_own_group_action') }}
                </a>
                <button class="welcome-wizard__skip-step" type="button" onclick="closeWizard()">{{ __('views.wizard.later') }}</button>
            </section>
        </div>

        <div class="welcome-wizard__footer">
            <button id="wizardPrevious" class="welcome-wizard__nav" type="button" onclick="previousWizardStep()" aria-label="{{ __('views.wizard.previous_step') }}" title="{{ __('views.wizard.previous_step') }}">
                <i class="fas fa-arrow-left" aria-hidden="true"></i>
            </button>
            <span class="welcome-wizard__counter"><span id="currentStep">1</span> / 3</span>
            <button id="wizardNext" class="welcome-wizard__nav welcome-wizard__nav--primary" type="button" onclick="nextWizardStep()" aria-label="{{ __('views.wizard.next_step') }}" title="{{ __('views.wizard.next_step') }}">
                <i class="fas fa-arrow-right" aria-hidden="true"></i>
            </button>
        </div>
    </section>
</div>

<style>
    .welcome-wizard {
        --wizard-surface: #fff;
        --wizard-text: #1d2c35;
        --wizard-muted: #63727b;
        --wizard-border: #dce5e9;
        --wizard-accent: #32759c;
        --wizard-tint: #edf4f7;
        position: fixed;
        inset: 0;
        z-index: 9999;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 16px;
        background: rgb(9 22 30 / 62%);
    }

    .welcome-wizard--dark {
        --wizard-surface: #142630;
        --wizard-text: #f0f5f7;
        --wizard-muted: #b6c4ca;
        --wizard-border: #304651;
        --wizard-accent: #70b1d5;
        --wizard-tint: #203945;
    }

    .welcome-wizard__dialog {
        position: relative;
        display: flex;
        flex-direction: column;
        width: min(100%, 440px);
        max-height: min(720px, calc(100dvh - 32px));
        overflow: auto;
        color: var(--wizard-text);
        background: var(--wizard-surface);
        border: 1px solid var(--wizard-border);
        border-radius: 14px;
        box-shadow: 0 24px 70px rgb(0 0 0 / 28%);
        animation: wizard-enter 220ms ease-out both;
    }

    .welcome-wizard__close,
    .welcome-wizard__nav {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 42px;
        height: 42px;
        color: var(--wizard-text);
        background: var(--wizard-tint);
        border: 1px solid var(--wizard-border);
        border-radius: 8px;
        cursor: pointer;
    }

    .welcome-wizard__close {
        position: absolute;
        top: 14px;
        right: 14px;
        z-index: 2;
    }

    .welcome-wizard__progress {
        display: flex;
        justify-content: center;
        gap: 8px;
        padding: 20px 68px 16px;
        border-bottom: 1px solid var(--wizard-border);
    }

    .wizard-dot {
        width: 22px;
        height: 4px;
        padding: 0;
        background: var(--wizard-border);
        border: 0;
        border-radius: 2px;
        cursor: pointer;
    }

    .wizard-dot.active {
        background: var(--wizard-accent);
    }

    .welcome-wizard__content {
        display: flex;
        flex: 1;
        align-items: center;
        min-height: 330px;
        padding: 34px 26px 26px;
        text-align: center;
    }

    .wizard-step {
        width: 100%;
        animation: wizard-enter 220ms ease-out both;
    }

    .wizard-step[hidden] {
        display: none;
    }

    .welcome-wizard__icon {
        display: grid;
        place-items: center;
        width: 56px;
        height: 56px;
        margin: 0 auto 18px;
        color: var(--wizard-accent);
        background: var(--wizard-tint);
        border: 1px solid var(--wizard-border);
        border-radius: 12px;
        font-size: 23px;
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
        font-size: 23px;
        line-height: 1.25;
    }

    .welcome-wizard__copy,
    .welcome-wizard__notice {
        margin: 0 auto 20px;
        color: var(--wizard-muted);
        font-size: 14px;
        line-height: 1.6;
    }

    .welcome-wizard__group {
        display: flex;
        flex-direction: column;
        gap: 8px;
        margin: 0 0 16px;
        padding: 14px;
        text-align: left;
        background: var(--wizard-tint);
        border: 1px solid var(--wizard-border);
        border-left: 3px solid var(--wizard-accent);
        border-radius: 8px;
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
        color: #fff;
        background: #315f7d;
        border: 1px solid #315f7d;
        border-radius: 7px;
        font: inherit;
        font-size: 14px;
        font-weight: 700;
        text-decoration: none;
        cursor: pointer;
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
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        padding: 16px 22px;
        border-top: 1px solid var(--wizard-border);
    }

    .welcome-wizard__counter {
        color: var(--wizard-muted);
        font-size: 12px;
    }

    .welcome-wizard__nav--primary {
        color: #fff;
        background: #315f7d;
        border-color: #315f7d;
    }

    .welcome-wizard__nav:disabled {
        opacity: 0.45;
        cursor: default;
    }

    @keyframes wizard-enter {
        from { opacity: 0; transform: translateY(7px); }
        to { opacity: 1; transform: translateY(0); }
    }

    @media (prefers-reduced-motion: reduce) {
        .welcome-wizard__dialog,
        .wizard-step {
            animation: none;
        }
    }
</style>

<script>
    let currentWizardStep = 1;
    const totalWizardSteps = 3;
    const wizardElement = document.getElementById('welcomeWizard');
    const wizardStorageKey = `offsideclub_onboarding_v1_${wizardElement?.dataset.userId ?? 'guest'}`;

    function goToWizardStep(step) {
        currentWizardStep = Math.min(Math.max(step, 1), totalWizardSteps);
        localStorage.setItem(`${wizardStorageKey}:step`, String(currentWizardStep));
        updateWizardDisplay();
    }

    function updateWizardDisplay() {
        document.querySelectorAll('.wizard-step').forEach((stepElement) => {
            const isActive = Number(stepElement.dataset.step) === currentWizardStep;
            stepElement.hidden = !isActive;
            stepElement.setAttribute('aria-hidden', String(!isActive));
        });

        document.querySelectorAll('.wizard-dot').forEach((dot) => {
            const isActive = Number(dot.dataset.step) === currentWizardStep;
            dot.classList.toggle('active', isActive);
            dot.setAttribute('aria-current', isActive ? 'step' : 'false');
        });

        document.getElementById('currentStep').textContent = currentWizardStep;
        document.getElementById('wizardPrevious').disabled = currentWizardStep === 1;
    }

    function nextWizardStep() {
        if (currentWizardStep < totalWizardSteps) {
            goToWizardStep(currentWizardStep + 1);
            return;
        }

        closeWizard();
    }

    function previousWizardStep() {
        goToWizardStep(currentWizardStep - 1);
    }

    function openWizard(step = 1) {
        wizardElement.style.display = 'flex';
        goToWizardStep(step);
    }

    function closeWizard() {
        wizardElement.style.display = 'none';
        localStorage.setItem(wizardStorageKey, 'dismissed');
        localStorage.removeItem(`${wizardStorageKey}:step`);
    }

    function closeWizardForNavigation() {
        wizardElement.style.display = 'none';
    }

    window.goToWizardStep = goToWizardStep;
    window.nextWizardStep = nextWizardStep;
    window.previousWizardStep = previousWizardStep;
    window.closeWizard = closeWizard;
    window.closeWizardForNavigation = closeWizardForNavigation;
    window.closeWizardAndGoTo = function(url) {
        closeWizard();
        window.location.href = url;
    };

    window.addEventListener('load', function() {
        const groupsCount = Number(wizardElement.dataset.groupsCount || 0);
        const continueOnboarding = wizardElement.dataset.continueOnboarding === 'true';
        const dismissed = localStorage.getItem(wizardStorageKey) === 'dismissed';
        const savedStep = Number(localStorage.getItem(`${wizardStorageKey}:step`) || 1);

        if (continueOnboarding) {
            openWizard(3);
        } else if (!dismissed && (groupsCount === 0 || savedStep > 1)) {
            openWizard(savedStep);
        }
    });
</script>
