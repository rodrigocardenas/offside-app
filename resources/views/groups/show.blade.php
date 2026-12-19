<x-app-layout
    :logo-url="asset('images/logo_alone.png')"
    alt-text="Offside Club"
>
    {{-- El nombre y las acciones van en el hero; el titulo del header solo aparece cuando el slider superior sale de pantalla (T60). --}}
    @section('navigation-title', $group->name)
    @section('navigation-title-reveal', '.group-top-carousel')
    @php
        // C4: en grupos publicos solo un admin de la app crea desafios; en el resto, cualquier miembro (o admin).
        $canCreatePreMatch = $group->canCreatePreMatch(auth()->user());
    @endphp

    @php
        $themeMode = auth()->user()->theme_mode ?? 'light';
        $isDark = $themeMode === 'dark';

        // Colores dinámicos
        if ($isDark) {
            // Default – Dark mode: verde
            $bgPrimary          = '#0a2e2c';
            $bgSecondary        = '#0f3d3a';
            $bgTertiary         = '#1a524e';
            $textPrimary        = '#ffffff';
            $textSecondary      = '#b0b0b0';
            $borderColor        = '#2a4a47';
            $accentColor        = '#00deb0';
            $accentDark         = '#17b796';
            $componentsBackground = '#1a524e';
            $buttonBgHover      = 'rgba(0, 222, 176, 0.12)';
        } else {
            // Default – Light mode: verde
            $bgPrimary          = '#f5f5f5';
            $bgSecondary        = '#f5f5f5';
            $bgTertiary         = '#ffffff';
            $textPrimary        = '#333333';
            $textSecondary      = '#999999';
            $borderColor        = '#e0e0e0';
            $accentColor        = '#00deb0';
            $accentDark         = '#17b796';
            $componentsBackground = '#ffffff';
            $buttonBgHover      = 'rgba(0, 222, 176, 0.08)';
        }

        // Theme variables for share modal
        $shareModalBg = $isDark ? '#10302d' : '#ffffff';
        $shareModalText = $isDark ? '#f1fff8' : '#333333';
        $shareModalBorder = $isDark ? '#1d4f4a' : '#e0e0e0';
        $shareTextareaBg = $isDark ? 'rgba(255,255,255,0.05)' : '#f5f5f5';
        $shareModalShadow = $isDark ? '0 14px 40px rgba(0, 0, 0, 0.55)' : '0 10px 40px rgba(0, 0, 0, 0.2)';
        $shareCloseColor = $isDark ? '#d5fdf0' : '#999999';

        // Phase 4 Optimization: topUsers is now pre-sorted by controller (database-level sorting)
        // Using $topUsers passed from controller instead of in-memory sortByDesc
        $topUsers = $topUsers ?? collect();
        // Fondo del grupo (portada de competicion > portada propia > por defecto): fuente unica en group-background.php
        $groupBackgroundUrl = (require resource_path('views/components/groups/group-background.php'))['for']($group);
    @endphp

    {{-- Estilos de .group-detail-hero en resources/css/components.css (compartidos con groups/invite-confirm) --}}

    <div class="min-h-screen p-1 md:p-6 pb-24" style="background: {{ $bgPrimary }}; color: {{ $textPrimary }}; margin-top: 3.75rem;">

        @php
            $onboardingUser = auth()->user();
            $onboardingNextStep = (int) $onboardingUser->onboarding_step === 5
                && $onboardingUser->onboarding_completed_at === null
                && $onboardingUser->onboarding_dismissed_at === null;
        @endphp
        @if($onboardingNextStep)
            {{-- Aviso de onboarding: queda el paso 5 (primera prediccion). Se muestra al cerrar el modal de invitacion. --}}
            <div id="onboardingNextBanner" class="onboarding-next-banner {{ $isDark ? 'onboarding-next-banner--dark' : '' }}" role="status" @if(session('open_invite_modal')) hidden @endif>
                <span class="onboarding-next-banner__icon" aria-hidden="true"><i class="fas fa-bullseye"></i></span>
                <p class="onboarding-next-banner__text">{{ __('views.groups.onboarding_next_hint') }}</p>
                <a class="onboarding-next-banner__cta" href="{{ route('home') }}">
                    {{ __('views.groups.onboarding_next_prediction') }}
                    <i class="fas fa-arrow-right" aria-hidden="true"></i>
                </a>
                <button type="button" class="onboarding-next-banner__close" aria-label="{{ __('views.groups.onboarding_next_close') }}" title="{{ __('views.groups.onboarding_next_close') }}">
                    <i class="fas fa-times" aria-hidden="true"></i>
                </button>
            </div>
        @endif

        {{-- Slider superior: tarjeta del grupo + ranking (una slide por vista, como #featuredGroupsCarousel del home) --}}
        <section class="group-top-carousel" aria-roledescription="carousel" aria-label="{{ __('views.groups.top_carousel_label') }}">
            <div class="group-top-carousel__track" id="groupTopCarousel">
                <div class="group-top-carousel__slide" role="group" aria-roledescription="slide" aria-label="{{ __('views.groups.carousel_slide', ['current' => 1, 'total' => 2]) }}">
                <section class="group-detail-hero {{ $isDark ? 'group-detail-hero--dark' : '' }}" style="--group-hero-image: url('{{ $groupBackgroundUrl }}');">
                    <div class="group-detail-hero__content">
                        @php
                            $categoryKey = 'views.groups.category_' . $group->category;
                            $heroEyebrow = $group->competition?->name
                                ?? (\Illuminate\Support\Facades\Lang::has($categoryKey) ? __($categoryKey) : \Illuminate\Support\Str::headline((string) $group->category));
                            $heroMembersCount = $group->users->count();
                        @endphp
                        <p class="group-detail-hero__eyebrow">{{ $heroEyebrow }}</p>
                        <h1>{{ $group->name }}</h1>
                        <div class="group-detail-hero__meta">
                            <span><i class="fas fa-users" aria-hidden="true"></i> {{ trans_choice('views.groups.members_count_label', $heroMembersCount, ['count' => $heroMembersCount]) }}</span>
                            @if($group->competition?->type === 'champions')
                                <span><i class="fas fa-trophy" aria-hidden="true"></i> UEFA Champions League</span>
                            @endif
                        </div>

                        @php
                            $isGroupCreator = auth()->id() === $group->created_by;
                            $canSeeSummary = $isGroupCreator || auth()->user()->is_admin;
                            // Con 4 botones (creador) Pre Match pasa a solo icono en pantallas estrechas
                            $heroActionsFull = $canSeeSummary && $isGroupCreator;
                        @endphp
                        <div class="group-detail-hero__actions {{ $heroActionsFull ? 'group-detail-hero__actions--full' : '' }}">
                            <button type="button"
                                    class="group-hero-btn group-hero-btn--primary"
                                    title="{{ __('views.groups.invite_friends_title') }}"
                                    onclick="showInviteModal(@js($group->name), @js(route('groups.invite', $group->code)))">
                                <i class="fas fa-share-alt" aria-hidden="true"></i>
                                <span>{{ __('views.groups.invite_action') }}</span>
                            </button>

                            @if ($canCreatePreMatch)
                                <button type="button"
                                        class="group-hero-btn group-hero-btn--glass pre-match-btn"
                                        title="{{ __('views.groups.pre_match_create') }}"
                                        aria-label="{{ __('views.groups.pre_match_create') }}"
                                        onclick="openPreMatchActionModal(@js($group->id))">
                                    <i class="fas fa-fire group-hero-btn__fire" aria-hidden="true"></i>
                                    <span class="group-hero-btn__label">{{ __('views.groups.pre_match') }}</span>
                                </button>
                            @else
                                <a href="{{ url('/groups', $group->id) }}/pre-matches"
                                   class="group-hero-btn group-hero-btn--glass"
                                   title="{{ __('views.groups.pre_match_view') }}"
                                   aria-label="{{ __('views.groups.pre_match_view') }}">
                                    <i class="fas fa-fire group-hero-btn__fire" aria-hidden="true"></i>
                                    <span class="group-hero-btn__label">{{ __('views.groups.pre_match') }}</span>
                                </a>
                            @endif

                            @if ($canSeeSummary)
                                <a href="{{ route('groups.summary', $group) }}"
                                   class="group-hero-btn group-hero-btn--glass group-hero-btn--icon"
                                   title="{{ __('views.groups.group_summary') }}"
                                   aria-label="{{ __('views.groups.group_summary') }}">
                                    <i class="fas fa-chart-line" aria-hidden="true"></i>
                                </a>
                            @endif

                            @if ($isGroupCreator)
                                <a href="{{ route('groups.edit', $group) }}"
                                   class="group-hero-btn group-hero-btn--glass group-hero-btn--icon"
                                   title="{{ __('views.groups.edit') }}"
                                   aria-label="{{ __('views.groups.edit') }}">
                                    <i class="fas fa-pen" aria-hidden="true"></i>
                                </a>
                            @endif
                        </div>
                    </div>
                </section>
                </div>

                <div class="group-top-carousel__slide" role="group" aria-roledescription="slide" aria-label="{{ __('views.groups.carousel_slide', ['current' => 2, 'total' => 2]) }}">
                <!-- Ranking compacto (contrato C3) -->
                @php
                    $rankingPreview = $rankingPreview ?? [];
                    $myRank = $myRank ?? null;
                    $medalClasses = [1 => 'gold', 2 => 'silver', 3 => 'bronze'];
                @endphp
                <section class="group-rank {{ $isDark ? 'group-rank--dark' : '' }}" aria-labelledby="groupRankTitle">
                    <div class="group-rank__header">
                        <h2 id="groupRankTitle" class="group-rank__title">
                            <i class="fas fa-trophy" aria-hidden="true"></i>
                            {{ __('views.rankings.title') }}
                        </h2>
                        @if($myRank)
                            <span class="group-rank__me">
                                {{ __('views.rankings.your_position') }}: #{{ $myRank['position'] }} · {{ number_format((int) $myRank['points'], 0, ',', '.') }} {{ __('views.rankings.points_short') }}
                            </span>
                        @endif
                        <a class="group-rank__more" href="{{ url('/groups', $group->id) }}/ranking">{{ __('messages.more') }}</a>
                    </div>

                    @if(count($rankingPreview) > 0)
                        <ol class="group-rank__slider" aria-label="{{ __('views.rankings.title') }}">
                            @foreach($rankingPreview as $row)
                                @php
                                    $rowPosition = (int) $row['position'];
                                    $rowName = (string) ($row['name'] ?? '');
                                    $rowInitial = mb_strtoupper(mb_substr(trim($rowName), 0, 1, 'UTF-8'), 'UTF-8') ?: '?';
                                    $medal = $medalClasses[$rowPosition] ?? null;
                                @endphp
                                <li class="group-rank__chip {{ !empty($row['is_me']) ? 'is-me' : '' }}" @if(!empty($row['is_me'])) aria-current="true" @endif>
                                    <span class="group-rank__avatar">
                                        @if(!empty($row['avatar_url']))
                                            <img src="{{ $row['avatar_url'] }}" alt="" width="32" height="32" loading="lazy">
                                        @else
                                            <span class="avatar-initials" style="--avatar-size: 32px;" aria-hidden="true">{{ $rowInitial }}</span>
                                        @endif
                                        <span class="group-rank__pos {{ $medal ? 'group-rank__pos--' . $medal : '' }}" aria-label="{{ __('views.rankings.position') }} {{ $rowPosition }}">
                                            @if($medal)<i class="fas fa-medal" aria-hidden="true"></i>@endif{{ $rowPosition }}
                                        </span>
                                    </span>
                                    <span class="group-rank__name" title="{{ $rowName }}">{{ $rowName }}</span>
                                    <span class="group-rank__points">{{ number_format((int) $row['points'], 0, ',', '.') }} {{ __('views.rankings.points_short') }}</span>
                                </li>
                            @endforeach
                        </ol>
                    @else
                        <p class="group-rank__empty">{{ __('views.rankings.no_players_yet') }}</p>
                    @endif
                </section>
                </div>
            </div>

            <div class="group-top-carousel__dots">
                @foreach([__('views.groups.carousel_group_card'), __('views.rankings.title')] as $dotIndex => $dotLabel)
                    <button type="button" class="group-top-carousel__dot {{ $dotIndex === 0 ? 'is-active' : '' }}" data-index="{{ $dotIndex }}"
                            aria-label="{{ __('views.groups.carousel_go_to', ['name' => $dotLabel]) }}" @if($dotIndex === 0) aria-current="true" @endif></button>
                @endforeach
            </div>
        </section>

        <script>
            // Slider superior (grupo + ranking): punto activo segun la slide mas cercana (offsetLeft),
            // clic en punto para saltar, recalculo en scroll y resize. Igual que #featuredGroupsCarousel.
            (function () {
                const track = document.getElementById('groupTopCarousel');
                if (!track) return;
                const dots = Array.from(track.parentElement.querySelectorAll('.group-top-carousel__dot'));
                const slides = Array.from(track.children);
                const reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                const slideLeft = (slide) => slide.offsetLeft - track.offsetLeft;

                function activeIndex() {
                    let best = 0;
                    let bestDistance = Infinity;
                    slides.forEach((slide, index) => {
                        const distance = Math.abs(slideLeft(slide) - track.scrollLeft);
                        if (distance < bestDistance) {
                            bestDistance = distance;
                            best = index;
                        }
                    });
                    return best;
                }

                function update() {
                    const current = activeIndex();
                    dots.forEach((dot, index) => {
                        const isActive = index === current;
                        dot.classList.toggle('is-active', isActive);
                        if (isActive) {
                            dot.setAttribute('aria-current', 'true');
                        } else {
                            dot.removeAttribute('aria-current');
                        }
                    });
                }

                let frame = null;
                track.addEventListener('scroll', function () {
                    if (frame) return;
                    frame = requestAnimationFrame(function () {
                        frame = null;
                        update();
                    });
                }, { passive: true });
                window.addEventListener('resize', update);

                dots.forEach(function (dot, index) {
                    dot.addEventListener('click', function () {
                        const slide = slides[index];
                        if (!slide) return;
                        track.scrollTo({ left: slideLeft(slide), behavior: reduceMotion ? 'auto' : 'smooth' });
                    });
                });

                update();
            })();
        </script>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
                <div>

                    <!-- Preguntas de Partidos (solo si NO es grupo quiz) -->
                    @if($group->category !== 'quiz')
                        <x-groups.group-match-questions :match-questions="$matchQuestions" :user-answers="$userAnswers" :current-matchday="$currentMatchday" :group="$group" :social-question="$socialQuestion ?? null" :theme-colors="compact('isDark', 'bgPrimary', 'bgSecondary', 'bgTertiary', 'textPrimary', 'textSecondary', 'borderColor', 'accentColor', 'accentDark', 'componentsBackground', 'buttonBgHover')" />
                    @endif

                    <!-- 🎮 Preguntas Quiz -->
                    @if(!empty($quizQuestions) && count($quizQuestions) > 0)
                        <x-quiz-carousel :quiz-questions="$quizQuestions" :group="$group" :theme-colors="compact('isDark', 'bgPrimary', 'bgSecondary', 'bgTertiary', 'textPrimary', 'textSecondary', 'borderColor', 'accentColor', 'accentDark', 'componentsBackground', 'buttonBgHover')" />
                    @endif

                    <!-- Pregunta Social -->
                    {{-- @if($group->users->count() >= 2)
                        @if($socialQuestion)
                            <x-groups.group-social-question :social-question="$socialQuestion" :user-answers="$userAnswers" :theme-colors="compact('isDark', 'bgPrimary', 'bgSecondary', 'bgTertiary', 'textPrimary', 'textSecondary', 'borderColor', 'accentColor', 'accentDark', 'componentsBackground', 'buttonBgHover')" />
                        @endif
                    @else
                        <x-groups.group-social-invite :group="$group" :theme-colors="compact('isDark', 'bgPrimary', 'bgSecondary', 'bgTertiary', 'textPrimary', 'textSecondary', 'borderColor', 'accentColor', 'accentDark', 'componentsBackground', 'buttonBgHover')" />
                    @endif --}}

                    {{-- Premio / penitencia: lectura para todos, edicion solo para el creador (modal en group-chat) --}}
                    @if ($group->reward_or_penalty || $isGroupCreator)
                        <div class="group-reward {{ $isDark ? 'group-reward--dark' : '' }}">
                            <div class="group-reward__chip" data-reward-chip @unless($group->reward_or_penalty) hidden @endunless>
                                <i class="fas fa-gift group-reward__icon" aria-hidden="true"></i>
                                <p class="group-reward__text">
                                    <strong>{{ __('views.groups.reward_punishment_chip') }}:</strong>
                                    <span class="reward-or-penalty-text">{{ $group->reward_or_penalty }}</span>
                                </p>
                                @if ($isGroupCreator)
                                    <button type="button" class="group-reward__edit" data-open-reward-penalty
                                            title="{{ __('views.groups.edit_reward_punishment') }}"
                                            aria-label="{{ __('views.groups.edit_reward_punishment') }}">
                                        <i class="fas fa-pen" aria-hidden="true"></i>
                                    </button>
                                @endif
                            </div>

                            @if ($isGroupCreator)
                                <button type="button" class="group-reward__add" data-open-reward-penalty data-reward-add @if($group->reward_or_penalty) hidden @endif>
                                    <i class="fas fa-gift" aria-hidden="true"></i>
                                    {{ __('views.groups.add_reward_punishment') }}
                                </button>
                            @endif
                        </div>
                    @endif
                </div>

                <!-- Chat del Grupo -->
                <x-groups.group-chat :group="$group" :theme-colors="compact('isDark', 'bgPrimary', 'bgSecondary', 'bgTertiary', 'textPrimary', 'textSecondary', 'borderColor', 'accentColor', 'accentDark', 'componentsBackground', 'buttonBgHover')" />
            </div>
        </div>

        <!-- Menú inferior fijo -->
        <x-layout.bottom-navigation active-item="grupo" />
         <!-- Botón flotante del chat -->
    @if (request()->route()->getName() !== 'groups.predictive-results')
        <button id="chatToggle" style="position: fixed; bottom: calc(141px + env(safe-area-inset-bottom, 0px)); right: 0.3rem; background: {{ $accentColor }}; color: #000; border-radius: 50%; padding: 1rem; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.3); transition: all 0.3s; display: flex; align-items: center; justify-content: center; z-index: 50; border: none; cursor: pointer;" class="hover:opacity-90">
            <svg xmlns="http://www.w3.org/2000/svg" style="height: 24px; width: 24px;" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z" />
            </svg>
            {{-- T72: badge = mensajes sin leer (lo rellena el chat Vue o, si no carga, el contador antiguo); oculto hasta saberlo --}}
            <span id="unreadCount" aria-hidden="true" style="position: absolute; top: -4px; right: -4px; background: #ef4444; color: white; font-size: 0.75rem; border-radius: 999px; min-width: 20px; height: 20px; padding: 0 5px; display: none; align-items: center; justify-content: center;"></span>
        </button>
    @endif

    </div>

    <!-- Modal de Feedback -->
    <div id="feedbackModal" class="app-modal" style="position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0, 0, 0, 0.5); display: none; align-items: center; justify-content: center; z-index: 9999; padding: 20px;">
        <div style="background: {{ $bgTertiary }}; border-radius: 16px; width: 100%; max-width: 480px; padding: 28px 24px; box-shadow: 0 10px 40px rgba(0, 0, 0, 0.2); border: 1px solid {{ $borderColor }};">

            {{-- Header --}}
            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 24px;">
                <h2 style="font-size: 22px; font-weight: 700; color: {{ $textPrimary }}; margin: 0; display: flex; align-items: center; gap: 12px;">
                    <i class="fas fa-comments" style="color: {{ $accentColor }};"></i>
                    Envíanos tu opinión
                </h2>
                <button id="closeFeedbackModal" style="background: none; border: none; font-size: 24px; color: {{ $textSecondary }}; cursor: pointer; padding: 0; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 6px; transition: all 0.2s ease;"
                    onmouseover="this.style.background='{{ $isDark ? 'rgba(255,255,255,0.1)' : 'rgba(0,0,0,0.05)' }}'; this.style.color='{{ $textPrimary }}';"
                    onmouseout="this.style.background='none'; this.style.color='{{ $textSecondary }}';">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            {{-- Descripción --}}
            <p style="color: {{ $textSecondary }}; font-size: 14px; margin-bottom: 20px; line-height: 1.5;">
                {{ __('views.feedback.description') }}
            </p>

            {{-- Formulario --}}
            <form id="feedbackForm" style="display: flex; flex-direction: column; gap: 16px;">
                @csrf

                {{-- Tipo de comentario --}}
                <div>
                    <label for="type" style="display: block; font-size: 14px; font-weight: 600; color: {{ $textPrimary }}; margin-bottom: 8px;">{{ __('views.feedback.type_label') }}</label>
                    <select id="type" name="type" style="width: 100%; background: {{ $bgSecondary }}; border: 1px solid {{ $borderColor }}; border-radius: 10px; padding: 12px 16px; color: {{ $textPrimary }}; font-size: 14px; cursor: pointer; transition: all 0.3s ease; box-sizing: border-box;"
                        onfocus="this.style.borderColor='{{ $accentColor }}'; this.style.boxShadow='0 0 0 3px {{ $isDark ? 'rgba(0, 222, 176, 0.1)' : 'rgba(0, 222, 176, 0.08)' }}';"
                        onblur="this.style.borderColor='{{ $borderColor }}'; this.style.boxShadow='none';">
                        <option value="suggestion" style="background: {{ $bgSecondary }}; color: {{ $textPrimary }};">{{ __('views.feedback.suggestion') }}</option>
                        <option value="bug" style="background: {{ $bgSecondary }}; color: {{ $textPrimary }};">{{ __('views.feedback.bug') }}</option>
                        <option value="compliment" style="background: {{ $bgSecondary }}; color: {{ $textPrimary }};">{{ __('views.feedback.compliment') }}</option>
                        <option value="other" style="background: {{ $bgSecondary }}; color: {{ $textPrimary }};">{{ __('views.feedback.other') }}</option>
                    </select>
                </div>

                {{-- Mensaje --}}
                <div>
                    <label for="message" style="display: block; font-size: 14px; font-weight: 600; color: {{ $textPrimary }}; margin-bottom: 8px;">{{ __('views.feedback.message_label') }}</label>
                    <textarea id="message" name="message" rows="4" required placeholder="{{ __('views.feedback.message_placeholder') }}"
                        style="width: 100%; background: {{ $bgSecondary }}; border: 1px solid {{ $borderColor }}; border-radius: 10px; padding: 12px 16px; color: {{ $textPrimary }}; font-size: 14px; font-family: inherit; resize: vertical; box-sizing: border-box; transition: all 0.3s ease;"
                        onfocus="this.style.borderColor='{{ $accentColor }}'; this.style.boxShadow='0 0 0 3px {{ $isDark ? 'rgba(0, 222, 176, 0.1)' : 'rgba(0, 222, 176, 0.08)' }}';"
                        onblur="this.style.borderColor='{{ $borderColor }}'; this.style.boxShadow='none';"></textarea>
                </div>

                {{-- Opción anónima --}}
                <div style="display: flex; align-items: center; gap: 10px; padding: 12px; background: {{ $bgSecondary }}; border-radius: 8px; border: 1px solid {{ $borderColor }};">
                    <input type="checkbox" id="is_anonymous" name="is_anonymous" style="width: 18px; height: 18px; cursor: pointer; accent-color: {{ $accentColor }};">
                    <label for="is_anonymous" style="font-size: 14px; color: {{ $textPrimary }}; cursor: pointer; margin: 0; flex: 1;">
                        <i class="fas fa-mask" style="margin-right: 6px; color: {{ $accentColor }};"></i> {{ __('views.feedback.anonymous') }}
                    </label>
                </div>

                {{-- Botones --}}
                <div style="display: flex; gap: 12px; margin-top: 8px;">
                    <button type="button" id="cancelFeedback" style="flex: 1; padding: 12px 16px; background: {{ $bgSecondary }}; border: 1px solid {{ $borderColor }}; border-radius: 10px; color: {{ $textPrimary }}; font-weight: 600; cursor: pointer; transition: all 0.2s ease; font-size: 15px;"
                        onmouseover="this.style.background='{{ $isDark ? '#1a524e' : '#f0f0f0' }}';"
                        onmouseout="this.style.background='{{ $bgSecondary }}';">
                        {{ __('views.settings.cancel') }}
                    </button>
                    <button type="submit" style="flex: 1; padding: 12px 16px; background: linear-gradient(135deg, {{ $accentDark }}, {{ $accentColor }}); border: none; border-radius: 10px; color: #000; font-weight: 600; cursor: pointer; transition: all 0.2s ease; font-size: 15px; display: flex; align-items: center; justify-content: center; gap: 8px;"
                        onmouseover="this.style.opacity='0.9'; this.style.transform='translateY(-1px)';"
                        onmouseout="this.style.opacity='1'; this.style.transform='translateY(0)';">
                        <i class="fas fa-paper-plane"></i> {{ __('views.feedback.submit') }}
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Invite Modal -->
    <div id="inviteModal" class="app-modal" style="position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0, 0, 0, 0.5); display: none; align-items: center; justify-content: center; z-index: 9999; padding: 20px;">
        <div style="background: {{ $shareModalBg }}; border: 1px solid {{ $shareModalBorder }}; border-radius: 16px; width: 100%; max-width: 420px; padding: 28px 24px; box-shadow: {{ $shareModalShadow }}; color: {{ $shareModalText }};">
            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 24px;">
                <h2 style="font-size: 24px; font-weight: 700; color: {{ $shareModalText }}; margin: 0;">{{ __('views.groups.share_group') }}</h2>
                <button onclick="document.getElementById('inviteModal').style.display = 'none'" style="background: none; border: none; font-size: 24px; color: {{ $shareCloseColor }}; cursor: pointer; padding: 0; width: 30px; height: 30px; display: flex; align-items: center; justify-content: center;">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div style="display: flex; flex-direction: column; gap: 16px;">
                <div>
                    <label for="inviteMessage" style="display: block; font-size: 14px; font-weight: 600; color: {{ $shareModalText }}; margin-bottom: 8px;">{{ __('views.groups.invitation_message') }}</label>
                    <textarea id="inviteMessage" rows="4" readonly
                              style="width: 100%; background: {{ $shareTextareaBg }}; border: 1px solid {{ $shareModalBorder }}; border-radius: 8px; padding: 12px 16px; color: {{ $shareModalText }}; font-size: 14px; font-family: 'Courier New', monospace; resize: none; box-sizing: border-box;"></textarea>
                </div>

                <div style="display: flex; gap: 12px; margin-top: 8px;">
                    <button type="button" onclick="copyInviteText(this)"
                            style="flex: 1; padding: 12px 16px; background: #17b796; border: none; border-radius: 8px; color: white; font-weight: 600; cursor: pointer; transition: all 0.3s ease; display: flex; align-items: center; justify-content: center; gap: 8px;"
                            onmouseover="this.style.background='#00deb0'"
                            onmouseout="this.style.background='#17b796'">
                        <i class="fas fa-copy"></i>
                        <span>{{ __('views.groups.copy') }}</span>
                    </button>
                    <button type="button" onclick="shareOnWhatsApp()"
                            style="flex: 1; padding: 12px 16px; background: #25D366; border: none; border-radius: 8px; color: white; font-weight: 600; cursor: pointer; transition: all 0.3s ease; display: flex; align-items: center; justify-content: center; gap: 8px;"
                            onmouseover="this.style.background='#20ba5a'"
                            onmouseout="this.style.background='#25D366'">
                        <i class="fab fa-whatsapp"></i>
                        <span>{{ __('views.groups.whatsapp') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
        (function() {
            if (window.__groupShareModalFromShowInit) {
                return;
            }
            window.__groupShareModalFromShowInit = true;

            function getInviteModal() {
                return document.getElementById('inviteModal');
            }

            function getInviteMessageField() {
                return document.getElementById('inviteMessage');
            }

            document.addEventListener('DOMContentLoaded', function() {
                const modal = getInviteModal();
                if (!modal) {
                    return;
                }
                modal.addEventListener('click', function(e) {
                    if (e.target === modal) {
                        modal.style.display = 'none';
                    }
                });
            });

            window.showInviteModal = function(groupName, inviteUrl) {
                const modal = getInviteModal();
                const messageArea = getInviteMessageField();
                if (!modal || !messageArea) {
                    return;
                }

                // Extraer el código del grupo de la URL
                const code = inviteUrl.split('/').pop();

                // Crear URL clickeable: inviteUrl corta
                // WhatsApp la reconocerá como URL válida y la hará clickeable
                const inviteUrlShort = window.location.origin + '/invite/' + code;
                const inviteUrlFull = window.location.origin + '/groups/invite/' + code;

                // Mensaje con URL HTTPS clickeable en WhatsApp
                const message = `¡Únete al grupo "${groupName}" en Offside Club!\n\n${inviteUrlShort}\n\n¡Ven a competir con nosotros!`;
                messageArea.value = message;

                // Guardar URLs para luego usarlas
                messageArea.dataset.inviteUrl = inviteUrlShort;
                messageArea.dataset.inviteUrlFull = inviteUrlFull;
                messageArea.dataset.code = code;

                modal.style.display = 'flex';
            };

            window.copyInviteText = function(button) {
                const messageArea = getInviteMessageField();
                if (!messageArea) {
                    return;
                }
                const text = messageArea.value;

                const onSuccess = () => showCopyFeedback(button);

                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(onSuccess).catch(() => {
                        if (copyToClipboardFallback(text)) {
                            onSuccess();
                        }
                    });
                } else {
                    if (copyToClipboardFallback(text)) {
                        onSuccess();
                    }
                }
            };

            window.shareOnWhatsApp = function() {
                const messageArea = getInviteMessageField();
                if (!messageArea) {
                    return;
                }

                const text = messageArea.value;

                // Enviar mensaje con URL HTTPS clickeable
                // WhatsApp reconocerá la URL y la hará clickeable automáticamente
                const encodedMessage = encodeURIComponent(text);
                const whatsappUrl = `https://wa.me/?text=${encodedMessage}`;
                window.open(whatsappUrl, '_blank', 'noopener,noreferrer');
            };

            function copyToClipboardFallback(text) {
                try {
                    const textarea = document.createElement('textarea');
                    textarea.value = text;
                    textarea.style.position = 'fixed';
                    textarea.style.opacity = '0';
                    document.body.appendChild(textarea);
                    textarea.select();
                    document.execCommand('copy');
                    document.body.removeChild(textarea);
                    return true;
                } catch (err) {
                    console.error('Error al copiar:', err);
                    return false;
                }
            }

            function showCopyFeedback(button) {
                if (!button) {
                    return;
                }
                const originalText = button.innerHTML;
                button.innerHTML = '<i class="fas fa-check"></i><span>Copiado!</span>';
                button.style.background = '#28a745';
                setTimeout(() => {
                    button.innerHTML = originalText;
                    button.style.background = '#17b796';
                }, 2000);
            }
        })();
    </script>

    {{-- Modales de crear Pre Match: solo para quien puede crear desafios (C4) --}}
    @if ($canCreatePreMatch)
    <!-- Pre Match Action Modal -->
    <div id="preMatchActionModal" class="app-modal" style="position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0, 0, 0, 0.5); display: none; align-items: center; justify-content: center; z-index: 9999; padding: 20px;">
        <div style="background: {{ $bgTertiary }}; border-radius: 16px; width: 100%; max-width: 400px; padding: 28px 24px; box-shadow: 0 10px 40px rgba(0, 0, 0, 0.2); border: 1px solid {{ $borderColor }};">
            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 24px;">
                <h2 style="font-size: 22px; font-weight: 700; color: {{ $textPrimary }}; margin: 0; display: flex; align-items: center; gap: 12px;">
                    <i class="fas fa-fire" style="color: #ff6b6b;"></i>
                    Pre Match
                </h2>
                <button onclick="document.getElementById('preMatchActionModal').style.display = 'none'" style="background: none; border: none; font-size: 24px; color: {{ $textSecondary }}; cursor: pointer; padding: 0; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; border-radius: 6px; transition: all 0.2s ease;"
                    onmouseover="this.style.background='{{ $isDark ? 'rgba(255,255,255,0.1)' : 'rgba(0,0,0,0.05)' }}'; this.style.color='{{ $textPrimary }}';"
                    onmouseout="this.style.background='none'; this.style.color='{{ $textSecondary }}';">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <p style="color: {{ $textSecondary }}; font-size: 14px; margin-bottom: 20px; line-height: 1.5;">
                ¿Qué deseas hacer?
            </p>

            <div style="display: flex; flex-direction: column; gap: 12px;">
                <button type="button"
                        onclick="closePreMatchActionModal(); openCreatePreMatchModal(document.getElementById('preMatchGroupId').value);"
                        style="width: 100%; padding: 14px 16px; background: linear-gradient(135deg, #ff6b6b, #ff8787); border: none; border-radius: 10px; color: white; font-weight: 600; cursor: pointer; transition: all 0.2s ease; font-size: 15px; display: flex; align-items: center; justify-content: center; gap: 8px;"
                        onmouseover="this.style.opacity='0.9'; this.style.transform='translateY(-1px)';"
                        onmouseout="this.style.opacity='1'; this.style.transform='translateY(0)';">
                    <i class="fas fa-plus"></i>
                    <span>Crear nuevo Pre Match</span>
                </button>

                <button type="button"
                        onclick="window.location.href = '/groups/' + document.getElementById('preMatchGroupId').value + '/pre-matches';"
                        style="width: 100%; padding: 14px 16px; background: {{ $isDark ? '#1a524e' : '#e5f3f0' }}; border: 2px solid {{ $accentColor }}; border-radius: 10px; color: {{ $accentColor }}; font-weight: 600; cursor: pointer; transition: all 0.2s ease; font-size: 15px; display: flex; align-items: center; justify-content: center; gap: 8px;"
                        onmouseover="this.style.background='{{ $accentColor }}'; this.style.color='#003b2f';"
                        onmouseout="this.style.background='{{ $isDark ? '#1a524e' : '#e5f3f0' }}'; this.style.color='{{ $accentColor }}';">
                    <i class="fas fa-eye"></i>
                    <span>Ver Pre Matches</span>
                </button>
            </div>
        </div>
    </div>

    <input type="hidden" id="preMatchGroupId" value="0">

    <script>
        function openPreMatchActionModal(groupId) {
            document.getElementById('preMatchGroupId').value = groupId;
            document.getElementById('preMatchActionModal').style.display = 'flex';
        }

        function closePreMatchActionModal() {
            document.getElementById('preMatchActionModal').style.display = 'none';
        }

        // Cerrar modal al hacer clic en el fondo
        document.getElementById('preMatchActionModal').addEventListener('click', function(e) {
            if (e.target === this) {
                closePreMatchActionModal();
            }
        });
    </script>

    <!-- Pre Match Modal -->
    @include('components.modals.create-pre-match-modal', [
        'myGroupPoints' => $myGroupPoints ?? null,
        'isDark' => $isDark,
        'bgPrimary' => $bgPrimary,
        'bgSecondary' => $bgSecondary,
        'bgTertiary' => $bgTertiary,
        'textPrimary' => $textPrimary,
        'textSecondary' => $textSecondary,
        'borderColor' => $borderColor,
        'accentColor' => $accentColor,
        'accentDark' => $accentDark,
    ])
    @endif

    @if($onboardingNextStep ?? false)
        <template id="onboardingNextCtaTemplate">
            <a class="onboarding-next-cta" href="{{ route('home') }}" data-onboarding-next-cta>
                {{ __('views.groups.onboarding_next_prediction') }}
                <i class="fas fa-arrow-right" aria-hidden="true"></i>
            </a>
        </template>
        <style>
            .onboarding-next-banner {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 10px 12px;
                margin: 0 4px 12px;
                padding: 12px 44px 12px 14px;
                position: relative;
                color: #173a30;
                background: #ecfbf5;
                border: 1px solid rgb(0 222 176 / 45%);
                border-radius: 14px;
                box-shadow: 0 4px 12px rgb(0 59 47 / 8%);
            }

            .onboarding-next-banner[hidden] {
                display: none;
            }

            .onboarding-next-banner--dark {
                color: #e8fff5;
                background: #10342c;
                border-color: rgb(0 222 176 / 40%);
                box-shadow: none;
            }

            .onboarding-next-banner__icon {
                display: grid;
                flex: 0 0 32px;
                place-items: center;
                width: 32px;
                height: 32px;
                color: #063d31;
                background: #00deb0;
                border-radius: 10px;
            }

            .onboarding-next-banner__text {
                flex: 1 1 160px;
                margin: 0;
                font-size: 13px;
                line-height: 1.4;
            }

            .onboarding-next-banner__cta,
            .onboarding-next-cta {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 8px;
                box-sizing: border-box;
                min-height: 40px;
                padding: 9px 14px;
                color: #087c61;
                background: transparent;
                border: 1.5px solid #00deb0;
                border-radius: 10px;
                font-size: 13.5px;
                font-weight: 700;
                text-decoration: none;
                transition: background 160ms ease;
            }

            .onboarding-next-banner--dark .onboarding-next-banner__cta {
                color: #c9ffed;
            }

            .onboarding-next-banner__cta:hover,
            .onboarding-next-cta:hover {
                background: rgb(0 222 176 / 12%);
            }

            .onboarding-next-cta {
                width: 100%;
                margin-top: 12px;
                color: inherit;
            }

            .onboarding-next-banner__cta:focus-visible,
            .onboarding-next-cta:focus-visible,
            .onboarding-next-banner__close:focus-visible {
                outline: 3px solid #00deb0;
                outline-offset: 2px;
            }

            .onboarding-next-banner__close {
                position: absolute;
                top: 8px;
                right: 8px;
                display: grid;
                place-items: center;
                width: 30px;
                height: 30px;
                padding: 0;
                color: inherit;
                background: none;
                border: 0;
                border-radius: 8px;
                opacity: 0.7;
                cursor: pointer;
            }

            .onboarding-next-banner__close:hover {
                opacity: 1;
            }

            @media (prefers-reduced-motion: reduce) {
                .onboarding-next-banner__cta,
                .onboarding-next-cta {
                    transition: none;
                }
            }
        </style>
        <script>
            // Onboarding (paso 5 pendiente): CTA dentro del modal de invitacion y aviso al cerrarlo.
            // Puede haber mas de un #inviteModal en la pagina: se usa el que devuelve getElementById,
            // que es el mismo que abre window.showInviteModal.
            document.addEventListener('DOMContentLoaded', function () {
                const banner = document.getElementById('onboardingNextBanner');
                const template = document.getElementById('onboardingNextCtaTemplate');
                const modal = document.getElementById('inviteModal');
                const bannerKey = 'onboarding_next_banner_closed_{{ auth()->id() }}';
                let bannerClosed = false;
                try { bannerClosed = sessionStorage.getItem(bannerKey) === '1'; } catch (e) {}

                const showBanner = () => {
                    if (banner && !bannerClosed) {
                        banner.hidden = false;
                    }
                };

                if (banner) {
                    if (bannerClosed) {
                        banner.hidden = true;
                    }
                    banner.querySelector('.onboarding-next-banner__close')?.addEventListener('click', function () {
                        banner.hidden = true;
                        bannerClosed = true;
                        try { sessionStorage.setItem(bannerKey, '1'); } catch (e) {}
                    });
                }

                if (!modal) {
                    showBanner();
                    return;
                }

                // CTA secundario debajo de Copiar / WhatsApp
                const panel = modal.firstElementChild;
                if (panel && template && !panel.querySelector('[data-onboarding-next-cta]')) {
                    panel.appendChild(template.content.cloneNode(true));
                }

                // Al cerrar el modal sin pulsar el CTA, aparece el aviso
                const isOpen = () => modal.style.display !== 'none' && modal.style.display !== '';
                let wasOpen = isOpen();
                new MutationObserver(function () {
                    const open = isOpen();
                    if (wasOpen && !open) {
                        showBanner();
                    }
                    wasOpen = open;
                }).observe(modal, { attributes: true, attributeFilter: ['style'] });
            });
        </script>
    @endif

    @if(session('open_invite_modal'))
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                if (typeof window.showInviteModal === 'function') {
                    window.showInviteModal(@js($group->name), @js(route('groups.invite', $group->code)));
                }
            });
        </script>
    @endif
</x-app-layout>
<style>
    .hide-scrollbar::-webkit-scrollbar {
        display: none;
    }
    .hide-scrollbar {
        -ms-overflow-style: none;
        scrollbar-width: none;
    }
    .question-indicator.active {
        background-color: theme('colors.offside-secondary');
    }
</style>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        const container = document.getElementById('predictiveQuestionsCarousel');
        const indicators = document.querySelectorAll('.question-indicator');
        let currentIndex = 0;

        // Sin carrusel (0 preguntas) o sin indicadores no hay nada que sincronizar
        if (!container || indicators.length === 0) {
            return;
        }

        // Actualizar indicadores al hacer scroll
        container.addEventListener('scroll', () => {
            const scrollPosition = container.scrollLeft;
            const itemWidth = container.offsetWidth;
            currentIndex = Math.round(scrollPosition / itemWidth);
            updateIndicators();
        });

        // Click en los indicadores
        indicators.forEach((indicator, index) => {
            indicator.addEventListener('click', () => {
                const itemWidth = container.offsetWidth;
                container.scrollTo({
                    left: itemWidth * index,
                    behavior: 'smooth'
                });
                currentIndex = index;
                updateIndicators();
            });
        });

        function updateIndicators() {
            indicators.forEach((indicator, index) => {
                indicator.classList.toggle('active', index === currentIndex);
            });
        }

        // Inicializar indicadores
        updateIndicators();
    });
</script>
<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Función para actualizar el contador de mensajes no leídos
        // T72: con el chat Vue activo (window.groupChatIsland) estos manejadores antiguos no actuan
        function updateUnreadCount() {
            if (window.groupChatIsland) return;
            fetch(`{{ route('chat.unread-count', $group) }}`, { headers: { 'Accept': 'application/json' } })
                .then(response => response.json())
                .then(data => {
                    if (window.groupChatIsland) return;
                    const unreadCount = document.getElementById('unreadCount');
                    if (!unreadCount) return;
                    unreadCount.textContent = data.unread_count > 99 ? '99+' : data.unread_count;
                    unreadCount.style.display = data.unread_count > 0 ? 'flex' : 'none';
                })
                .catch(() => {});
        }

        // Actualizar el contador cada 30 segundos
        setInterval(updateUnreadCount, 30000);

        // Marcar mensajes como leídos cuando se hace clic en el botón del chat
        const chatToggle = document.getElementById('chatToggle');
        if (chatToggle) {
            chatToggle.addEventListener('click', function() {
                if (window.groupChatIsland) return;
                fetch(`{{ route('chat.mark-as-read', $group) }}`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                    }
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success || data.unread_count === 0) {
                        document.getElementById('unreadCount').style.display = 'none';
                    }
                });
            });
        }

        // Marcar mensajes como leídos cuando se hace scroll al chat
        const chatSection = document.getElementById('chatSection');
        const observer = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting && !window.groupChatIsland) {
                    fetch(`{{ route('chat.mark-as-read', $group) }}`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                        }
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success || data.unread_count === 0) {
                            document.getElementById('unreadCount').style.display = 'none';
                        }
                    });
                }
            });
        });

        if (chatSection) {
            observer.observe(chatSection);
        }

        // Actualizar el contador inicialmente
        updateUnreadCount();
    });
</script>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script>
    $(document).ready(function() {
        var hash = window.location.hash;
        // Acepta #question123 (enlaces antiguos) y #question-123 (enlace de primera prediccion del onboarding)
        var questionMatch = hash ? hash.match(/^#question-?(\d+)$/) : null;
        if(questionMatch) {
            var $target = $('#question' + questionMatch[1]);
            if($target.length && $target[0].scrollIntoView) {
                // Centra la tarjeta dentro de su carrusel horizontal
                $target[0].scrollIntoView({ block: 'nearest', inline: 'center' });
            }
            if($target.length) {
                // Sube dos niveles: el padre del padre del div con el id
                var $scrollTo = $target.parent().parent().parent();
                if($scrollTo.length) {
                    $('html, body').animate({
                        scrollTop: $scrollTo.offset().top - 40 // Ajusta el margen si lo necesitas
                    }, 600);
                } else {
                    $('html, body').animate({
                        scrollTop: $target.offset().top - 40
                    }, 600);
                }
            }
        }
    });
</script>
<script>
    $(document).ready(function() {
        // Abrir modal
        $('#openFeedbackModal').on('click', function(e) {
            console.log('Open feedback modal clicked');

            e.preventDefault();
            $('#feedbackModal').removeClass('hidden');
        });

        // Cerrar modal
        $('#closeFeedbackModal, #cancelFeedback').on('click', function() {
            $('#feedbackModal').addClass('hidden');
        });

        // Enviar formulario
        $('#feedbackForm').on('submit', function(e) {
            e.preventDefault();

            $.ajax({
                url: '{{ route("feedback.store") }}',
                method: 'POST',
                data: $(this).serialize(),
                success: function(response) {
                    window.showSuccessToast(response.message);
                    $('#feedbackModal').addClass('hidden');
                    $('#feedbackForm')[0].reset();
                },
                error: function(xhr) {
                    const errors = xhr.responseJSON.errors;
                    let errorMessage = 'Por favor, corrige los siguientes errores: ';

                    for (const field in errors) {
                        errorMessage += errors[field][0] + ' ';
                    }

                    window.showErrorToast(errorMessage);
                }
            });
        });
        $('#chatToggle').on('click', function() {
            if (window.groupChatIsland || !$('#chatSection').length) return; // T72: el chat Vue abre su panel
            $('html, body').animate({
                scrollTop: $('#chatSection').offset().top - 20
            }, 500);
        });
        console.log('Document ready');

        // Handle like button click
        $(document).on('click', '.like-btn', function(e) {
            e.preventDefault();
            const templateQuestionId = $(this).data('template-question-id');
            handleReaction(templateQuestionId, 'like');
        });

        // Handle dislike button click
        $(document).on('click', '.dislike-btn', function(e) {
            e.preventDefault();
            const templateQuestionId = $(this).data('template-question-id');
            handleReaction(templateQuestionId, 'dislike');
        });

        // Function to handle reaction (like/dislike)
        function handleReaction(templateQuestionId, type) {
            const url = '/questions/' + templateQuestionId + '/react';
            const token = $('meta[name="csrf-token"]').attr('content');

            $.ajax({
                url: url,
                type: 'POST',
                data: {
                    _token: token,
                    reaction: type
                },
                dataType: 'json',
                success: function(data) {
                    if (data.success) {
                        updateReactionColors(templateQuestionId, data.user_reaction);
                    }
                },
                error: function(xhr, status, error) {
                    console.error('Error:', error);
                }
            });
        }

        function updateReactionColors(templateQuestionId, reaction) {
            const likeButtons = $('.like-btn[data-template-question-id="' + templateQuestionId + '"]');
            const dislikeButtons = $('.dislike-btn[data-template-question-id="' + templateQuestionId + '"]');

            likeButtons.each(function() {
                const defaultColor = this.dataset.defaultColor || '';
                this.style.color = defaultColor;
            });

            dislikeButtons.each(function() {
                const defaultColor = this.dataset.defaultColor || '';
                this.style.color = defaultColor;
            });

            if (reaction === 'like') {
                likeButtons.each(function() {
                    const activeColor = this.dataset.activeColor || '#00deb0';
                    this.style.color = activeColor;
                });
            } else if (reaction === 'dislike') {
                dislikeButtons.each(function() {
                    const activeColor = this.dataset.activeColor || '#ef4444';
                    this.style.color = activeColor;
                });
            }
        }
    });
</script>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const countdownElements = document.querySelectorAll('.countdown');

        countdownElements.forEach(element => {
            const endTime = new Date(element.dataset.time).getTime();

            function updateCountdown() {
                const now = new Date().getTime();
                const timeLeft = endTime - now;

                if (timeLeft <= 0) {
                    element.textContent = 'Tiempo agotado';
                    return;
                }

                const days = Math.floor(timeLeft / (1000 * 60 * 60 * 24));
                const hours = Math.floor((timeLeft % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
                const minutes = Math.floor((timeLeft % (1000 * 60 * 60)) / (1000 * 60));

                element.textContent = `${days > 0 ? days + 'd ' : ''}${hours}h ${minutes}m `;
            }

            // Actualizar cada segundo
            updateCountdown();
            setInterval(updateCountdown, 1000);
        });

        const chatContainer = document.querySelector('.overflow-y-auto');

        if (chatContainer) {
            // Desplazar el contenedor al final
            chatContainer.scrollTop = chatContainer.scrollHeight;
        }
    });
</script>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Variable global temporal para guardar el último botón clickeado
        let lastClickedOptionButton = null;

        // Capturar clicks en los botones de opciones
        document.querySelectorAll('button[name="question_option_id"]').forEach(button => {
            button.addEventListener('click', function(e) {
                lastClickedOptionButton = this;
                // Permitir el submit normal
            });
        });

        // Capturar el envío de formularios de preguntas
        document.querySelectorAll('form[action*="questions.answer"]').forEach(form => {
            form.addEventListener('submit', function(e) {
                e.preventDefault();
                const formData = new FormData(this);

                // Si hay un botón clickeado, agregar su valor
                if (lastClickedOptionButton && lastClickedOptionButton.form === this) {
                    formData.set('question_option_id', lastClickedOptionButton.value);
                }

                fetch(this.action, {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                    }
                })
                .then(response => {
                    if (response.redirected) {
                        window.location.href = response.url;
                    } else {
                        return response.text();
                    }
                })
                .then(data => {
                    if (data) {
                        window.location.reload();
                    }
                })
                .catch(error => {
                    window.showErrorToast('Error al enviar la respuesta. Por favor, intenta nuevamente.');
                });
            });
        });
    });
</script>
<script>
    // Forzar actualización del Service Worker para solucionar problemas de caché
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.getRegistrations().then(function(registrations) {
            for(let registration of registrations) {
                registration.update();
                console.log('Service Worker actualizado');
            }
        });

        // Limpiar cache del service worker si es necesario
        if ('caches' in window) {
            caches.keys().then(function(cacheNames) {
                return Promise.all(
                    cacheNames.map(function(cacheName) {
                        if (cacheName.includes('offside-club')) {
                            console.log('Limpiando cache:', cacheName);
                            return caches.delete(cacheName);
                        }
                    })
                );
            });
        }
    }
</script>

<!-- Auto-scroll to answered quiz question on page load -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    setTimeout(() => {
        const fragment = window.location.hash.substring(1);

        if (fragment && fragment.startsWith('question')) {
            console.log('🎯 Buscando elemento:', fragment);

            const element = document.getElementById(fragment);

            if (element) {
                console.log('✅ Elemento encontrado:', element);
                console.log('📍 Posición del elemento:', element.getBoundingClientRect());

                // Método 1: scrollIntoView más simple
                element.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                console.log('✨ scrollIntoView ejecutado');

                // Método 2: forzar scroll con window.scrollTo después de un delay
                setTimeout(() => {
                    const scrollPos = element.getBoundingClientRect().top + window.pageYOffset - 100;
                    window.scrollTo({ top: scrollPos, behavior: 'smooth' });
                    console.log('📜 window.scrollTo ejecutado a:', scrollPos);
                }, 200);

            } else {
                console.warn('❌ No se encontró elemento con ID:', fragment);
            }
        }
    }, 800); // Aumentar a 800ms
});
</script>
