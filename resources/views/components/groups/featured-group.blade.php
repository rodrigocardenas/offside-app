@props([
    'group' => null,
    'groups' => null,
    'memberIds' => [],
    'quizGroup' => null,
    'title' => __('views.groups.featured_public_group')
])

@php
    $themeMode = auth()->user()->theme_mode ?? 'light';
    $isDark = $themeMode === 'dark';
    $bgPrimary = $isDark ? '#0a2e2c' : '#f5f5f5';
    $bgColor = $isDark ? '#0d3d3a' : '#f0fffe';
    $borderColor = $isDark ? '#1d5956' : '#d0f0ee';
    $textColor = $isDark ? '#ffffff' : '#333333';
    $secondaryText = $isDark ? '#b0e0dd' : '#666666';
    $badgeBg = '#00deb0';
    $accentColor = '#17b796';
    $accentDark = '#003b2f';
    $componentsBg = $isDark ? '#1a524e' : '#ffffff';
    $shadowDark = '0 8px 24px rgba(0, 222, 176, 0.15)';
    $shadowLight = '0 4px 12px rgba(0, 222, 176, 0.08)';

    // C6: una tarjeta por grupo publico de competicion (champions -> laliga -> premier).
    // Sin $groups (o vacio) se mantiene lo de antes: solo $group.
    $usesCompetitionGroups = $groups && count($groups) > 0;
    $publicCards = $usesCompetitionGroups ? collect($groups)->values() : collect($group ? [$group] : []);
    $memberIds = array_map('intval', (array) $memberIds);
    $groupBackground = require resource_path('views/components/groups/group-background.php');
@endphp

@if($publicCards->isNotEmpty() || $quizGroup)
<div class="mt-2">
    {{-- Título del carrusel --}}
    {{-- <div class="flex items-center gap-2 mb-6 px-4">
        <i class="fas fa-rocket" style="color: {{ $badgeBg }};"></i>
        <h2 class="text-base font-semibold" style="color: {{ $textColor }};">Grupos Destacados</h2>
    </div> --}}

    {{-- Carrusel --}}
    <div class="relative flex items-center mt-0">
        <!-- Contenedor de scroll con snap-scroll personalizado -->
        <div class="featured-carousel-wrapper" id="featuredGroupsCarousel">
            {{-- Cards de grupos publicos (una por competicion) --}}
            @foreach($publicCards as $group)
                @php
                    $competitionType = in_array($group->competition?->type, ['champions', 'laliga', 'premier'], true) ? $group->competition->type : '';
                    $isPublicMember = $usesCompetitionGroups
                        ? in_array((int) $group->id, $memberIds, true)
                        : auth()->user()->groups->contains($group->id);
                @endphp
                <div
                    class="featured-public-group-mount"
                    data-featured-public-group
                    data-group-name="{{ $group->name }}"
                    data-group-code="{{ $group->code }}"
                    data-members-count="{{ $group->users_count ?? $group->users()->count() }}"
                    data-group-url="{{ route('groups.show', $group->id) }}"
                    data-join-url="{{ route('groups.join') }}"
                    data-csrf-token="{{ csrf_token() }}"
                    data-is-member="{{ $isPublicMember ? 'true' : 'false' }}"
                    data-is-champions="{{ $competitionType === 'champions' ? 'true' : 'false' }}"
                    data-competition-type="{{ $competitionType }}"
                    data-cover-url="{{ $groupBackground['competition']($group) ?? '' }}"
                    data-is-dark="{{ $isDark ? 'true' : 'false' }}"
                    data-public-label="{{ __('views.groups.public') }}"
                    data-members-label="{{ __('views.groups.members') }}"
                    data-join-label="{{ __('views.groups.join_now') }}"
                    data-already-member-label="{{ __('views.groups.already_member') }}"
                    data-enter-label="{{ __('views.groups.enter') }}"
                    data-expiration-label="@if($group->expires_at){{ $group->isExpired() ? __('views.groups.expired') : __('views.groups.expires_in') . ': ' . $group->expires_at->diffForHumans() }}@endif"
                >
                    <a href="{{ route('groups.show', $group->id) }}">{{ $group->name }}</a>
                </div>
            @endforeach

            {{-- Card de Grupo Quiz (mismo ancho, margen y radius que la de Champions) --}}
            @if($quizGroup)
                <div class="featured-carousel-slide">
                    <a
                        class="featured-quiz-card"
                        href="{{ route('groups.show', $quizGroup->id) }}"
                        style="--quiz-card-bg: {{ $componentsBg }}; --quiz-card-border: {{ $borderColor }}; --quiz-card-text: {{ $textColor }}; --quiz-card-muted: {{ $secondaryText }};"
                    >
                        <span class="featured-quiz-card__badge">
                            <i class="fas fa-question-circle" aria-hidden="true"></i> Quiz
                        </span>

                        <h3 class="featured-quiz-card__name">{{ $quizGroup->name }}</h3>

                        <span class="featured-quiz-card__meta">
                            <i class="fas fa-users" aria-hidden="true"></i>
                            <strong>{{ $quizGroup->users->count() }}</strong> {{ __('views.groups.members') }}
                        </span>

                        <small class="featured-quiz-card__description">{{ __('views.groups.quiz_group_description') }}</small>
                    </a>
                </div>
            @endif
        </div>
    </div>

    {{-- Indicadores: solo si hay mas de una tarjeta --}}
    @php $cardCount = $publicCards->count() + ($quizGroup ? 1 : 0); @endphp
    @if($cardCount > 1)
        <div class="featured-carousel-indicators" style="--indicator-idle: {{ $borderColor }}; --indicator-active: {{ $badgeBg }};">
            @for($i = 0; $i < $cardCount; $i++)
                <button
                    type="button"
                    class="featured-group-indicator {{ $i === 0 ? 'is-active' : '' }}"
                    data-index="{{ $i }}"
                    aria-label="{{ $i + 1 }} / {{ $cardCount }}"
                    @if($i === 0) aria-current="true" @endif
                ></button>
            @endfor
        </div>
    @endif
</div>

<style>
    .featured-carousel-wrapper {
        overflow-x: auto;
        overflow-y: hidden;
        display: flex;
        gap: 16px;
        width: 100%;
        padding: 0 0 12px;
        scroll-behavior: smooth;
        scroll-snap-type: x mandatory;
        overscroll-behavior-x: contain;
        -webkit-overflow-scrolling: touch;
        scrollbar-width: none;
        -ms-overflow-style: none;
    }

    .featured-carousel-wrapper::-webkit-scrollbar {
        display: none;
    }

    /* Una tarjeta por vista: cada slide mide el 100% del carrusel */
    .featured-public-group-mount,
    .featured-carousel-slide {
        flex: 0 0 100%;
        width: 100%;
        scroll-snap-align: center;
        scroll-snap-stop: always;
    }

    .featured-quiz-card {
        box-sizing: border-box;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 12px;
        max-width: 560px;
        min-height: 200px;
        margin: 0 16px;
        padding: 16px;
        color: var(--quiz-card-text);
        background: var(--quiz-card-bg);
        border: 1px solid var(--quiz-card-border);
        border-radius: 16px;
        box-shadow: 0 4px 12px rgb(0 222 176 / 8%);
        text-align: center;
        text-decoration: none;
        transition: box-shadow 0.3s ease, transform 0.3s ease;
    }

    @media (min-width: 592px) {
        .featured-quiz-card {
            width: calc(100% - 32px);
            margin: 0 auto;
        }
    }

    .featured-quiz-card:hover {
        box-shadow: 0 8px 24px rgb(0 222 176 / 15%);
        transform: translateY(-2px);
    }

    .featured-quiz-card:focus-visible {
        outline: 3px solid #00deb0;
        outline-offset: 3px;
    }

    .featured-quiz-card__badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 16px;
        color: #fff;
        background: #8b5cf6;
        border-radius: 20px;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.5px;
        text-transform: uppercase;
    }

    .featured-quiz-card__name {
        max-width: 100%;
        margin: 0;
        overflow: hidden;
        color: var(--quiz-card-text);
        font-size: 16px;
        font-weight: 700;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .featured-quiz-card__meta {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        color: var(--quiz-card-muted);
        font-size: 13px;
    }

    .featured-quiz-card__meta i {
        color: #8b5cf6;
    }

    .featured-quiz-card__meta strong {
        color: var(--quiz-card-text);
    }

    .featured-quiz-card__description {
        max-width: 260px;
        color: var(--quiz-card-muted);
        font-style: italic;
    }

    .featured-carousel-indicators {
        display: flex;
        justify-content: center;
        gap: 8px;
        margin-top: 4px;
    }

    .featured-group-indicator {
        width: 8px;
        height: 8px;
        padding: 0;
        border: 0;
        border-radius: 999px;
        background: var(--indicator-idle);
        cursor: pointer;
        transition: width 0.25s ease, background 0.25s ease;
    }

    .featured-group-indicator.is-active {
        width: 20px;
        background: var(--indicator-active);
    }

    .featured-group-indicator:focus-visible {
        outline: 2px solid #00deb0;
        outline-offset: 2px;
    }

    @media (prefers-reduced-motion: reduce) {
        .featured-carousel-wrapper {
            scroll-behavior: auto;
        }

        .featured-quiz-card,
        .featured-group-indicator {
            transition: none;
        }

        .featured-quiz-card:hover {
            transform: none;
        }
    }
</style>

@if($cardCount > 1)
<script>
    // Indicador del carrusel: calcula la tarjeta activa con el ancho y la posicion reales de cada slide
    document.addEventListener('DOMContentLoaded', function () {
        const carousel = document.getElementById('featuredGroupsCarousel');
        if (!carousel) return;

        const indicators = Array.from(document.querySelectorAll('.featured-group-indicator'));
        const slides = () => Array.from(carousel.children);
        const slideLeft = (slide) => slide.offsetLeft - carousel.offsetLeft;

        const activeIndex = () => {
            const items = slides();
            let best = 0;
            let bestDistance = Infinity;
            items.forEach((slide, index) => {
                const distance = Math.abs(slideLeft(slide) - carousel.scrollLeft);
                if (distance < bestDistance) {
                    bestDistance = distance;
                    best = index;
                }
            });
            return best;
        };

        const updateIndicators = () => {
            const current = activeIndex();
            indicators.forEach((indicator, index) => {
                const isActive = index === current;
                indicator.classList.toggle('is-active', isActive);
                if (isActive) {
                    indicator.setAttribute('aria-current', 'true');
                } else {
                    indicator.removeAttribute('aria-current');
                }
            });
        };

        let frame = null;
        carousel.addEventListener('scroll', () => {
            if (frame) return;
            frame = requestAnimationFrame(() => {
                frame = null;
                updateIndicators();
            });
        }, { passive: true });
        window.addEventListener('resize', updateIndicators);

        indicators.forEach((indicator, index) => {
            indicator.addEventListener('click', () => {
                const slide = slides()[index];
                if (!slide) return;
                carousel.scrollTo({ left: slideLeft(slide), behavior: 'smooth' });
            });
        });

        updateIndicators();
    });
</script>
@endif
@endif
