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
    data-onboarding-completed="{{ session('onboarding_completed') ? 'true' : 'false' }}"
    aria-hidden="true"
    role="region"
    aria-labelledby="welcomeWizardTitle"
>
    <header class="welcome-wizard__topbar">
        <div class="welcome-wizard__brand">
            <span class="welcome-wizard__brand-mark" aria-hidden="true"><i class="fas fa-futbol"></i></span>
            <span>Offside Club<small>{{ __('views.wizard.welcome') }}</small></span>
        </div>

        <div class="welcome-wizard__progress" aria-label="{{ __('views.wizard.step') }}">
            @for($step = 1; $step <= 3; $step++)
                <button class="wizard-dot {{ $step === 1 ? 'active' : '' }}" type="button" data-step="{{ $step }}" onclick="goToWizardStep({{ $step }})" aria-label="{{ __('views.wizard.step') }} {{ $step }}"></button>
            @endfor
        </div>

        <button class="welcome-wizard__close" type="button" onclick="closeWizard()" aria-label="{{ __('views.wizard.close') }}" title="{{ __('views.wizard.close') }}">
            <i class="fas fa-times" aria-hidden="true"></i>
        </button>
    </header>

    <main class="welcome-wizard__stage">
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
    </main>

    <footer class="welcome-wizard__footer">
        <button id="wizardPrevious" class="welcome-wizard__nav" type="button" onclick="previousWizardStep()" aria-label="{{ __('views.wizard.previous_step') }}" title="{{ __('views.wizard.previous_step') }}">
            <i class="fas fa-arrow-left" aria-hidden="true"></i>
        </button>
        <span class="welcome-wizard__counter"><span id="currentStep">1</span><span> / 3</span></span>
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
</style>

<script>
    let currentWizardStep = 1;
    const totalWizardSteps = 3;
    const wizardElement = document.getElementById('welcomeWizard');
    const wizardStorageKey = `offsideclub_onboarding_v1_${wizardElement?.dataset.userId ?? 'guest'}`;

    function goToWizardStep(step) {
        const nextStep = Math.min(Math.max(step, 1), totalWizardSteps);
        wizardElement.dataset.direction = nextStep >= currentWizardStep ? 'forward' : 'backward';
        currentWizardStep = nextStep;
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
        wizardElement.setAttribute('aria-hidden', 'false');
        document.body.classList.add('onboarding-open');
        goToWizardStep(step);
    }

    function closeWizard() {
        wizardElement.style.display = 'none';
        wizardElement.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('onboarding-open');
        localStorage.setItem(wizardStorageKey, 'dismissed');
        localStorage.removeItem(`${wizardStorageKey}:step`);
    }

    function closeWizardForNavigation() {
        wizardElement.style.display = 'none';
        wizardElement.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('onboarding-open');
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
        const onboardingCompleted = wizardElement.dataset.onboardingCompleted === 'true';
        const dismissed = ['dismissed', 'complete'].includes(localStorage.getItem(wizardStorageKey));
        const savedStep = Number(localStorage.getItem(`${wizardStorageKey}:step`) || 1);

        if (onboardingCompleted) {
            localStorage.setItem(wizardStorageKey, 'complete');
            localStorage.removeItem(`${wizardStorageKey}:step`);
        } else if (continueOnboarding) {
            openWizard(3);
        } else if (!dismissed && (groupsCount === 0 || savedStep > 1)) {
            openWizard(savedStep);
        }
    });
</script>

<style>
    body.onboarding-open {
        overflow: hidden;
    }
</style>
