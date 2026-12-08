{{--
    Confirmacion de invitacion a un grupo (contrato C2).
    Variables: $group (con creator, competition y users_count), $code, $isMember, $isExpired, $coverUrl.
--}}
@php
    $themeMode = auth()->user()->theme_mode ?? 'light';
    $isDark = $themeMode === 'dark';
    $layout = $isDark ? 'mobile-dark-layout' : 'mobile-light-layout';

    $categoryKey = 'views.groups.category_' . $group->category;
    $eyebrow = $group->competition?->name
        ?? (\Illuminate\Support\Facades\Lang::has($categoryKey) ? __($categoryKey) : \Illuminate\Support\Str::headline((string) $group->category));
    $membersCount = (int) ($group->users_count ?? 0);
    $creatorName = $group->creator?->name;
@endphp

<x-dynamic-layout :layout="$layout">
    @section('navigation-title', __('views.invite.page_title'))

    <div class="main-container">
        <x-layout.header-profile
            :logo-url="asset('images/logo_alone.png')"
            alt-text="Offside Club"
        />

        <main class="invite-confirm {{ $isDark ? 'invite-confirm--dark' : '' }}">
            <p class="invite-confirm__intro">
                <i class="fas fa-envelope-open-text" aria-hidden="true"></i>
                {{ __('views.invite.invited_title') }}
            </p>

            <section class="group-detail-hero {{ $isDark ? 'group-detail-hero--dark' : '' }} invite-confirm__hero" style="--group-hero-image: url('{{ $coverUrl }}');">
                <div class="group-detail-hero__content">
                    <p class="group-detail-hero__eyebrow">{{ $eyebrow }}</p>
                    <h1>{{ $group->name }}</h1>
                    <div class="group-detail-hero__meta">
                        <span><i class="fas fa-users" aria-hidden="true"></i> {{ trans_choice('views.groups.members_count_label', $membersCount, ['count' => $membersCount]) }}</span>
                        @if($creatorName)
                            <span><i class="fas fa-user" aria-hidden="true"></i> {{ __('views.invite.created_by', ['name' => $creatorName]) }}</span>
                        @endif
                    </div>
                </div>
            </section>

            <div class="invite-confirm__panel">
                @if($isMember)
                    <p class="invite-confirm__status invite-confirm__status--ok">
                        <i class="fas fa-circle-check" aria-hidden="true"></i>
                        {{ __('views.invite.already_member') }}
                    </p>
                    <div class="invite-confirm__actions">
                        <a class="groups-action-button groups-action-button--primary" href="{{ route('groups.show', $group) }}">
                            <i class="fas fa-arrow-right" aria-hidden="true"></i>
                            {{ __('views.invite.go_to_group') }}
                        </a>
                    </div>
                @elseif($isExpired)
                    <p class="invite-confirm__status invite-confirm__status--expired">
                        <i class="fas fa-flag-checkered" aria-hidden="true"></i>
                        {{ __('views.invite.expired_title') }}
                    </p>
                    <p class="invite-confirm__text">{{ __('views.invite.expired_text') }}</p>
                    <div class="invite-confirm__actions">
                        <a class="groups-action-button groups-action-button--primary" href="{{ route('home') }}">
                            <i class="fas fa-house" aria-hidden="true"></i>
                            {{ __('views.invite.go_home') }}
                        </a>
                    </div>
                @else
                    <p class="invite-confirm__text">{{ __('views.invite.invited_text') }}</p>
                    <form class="invite-confirm__actions" method="POST" action="{{ route('invite.accept', $code) }}" onsubmit="this.querySelector('button[type=submit]').disabled = true;">
                        @csrf
                        <button class="groups-action-button groups-action-button--primary" type="submit">
                            <i class="fas fa-user-plus" aria-hidden="true"></i>
                            {{ __('views.invite.join') }}
                        </button>
                        <a class="groups-action-button groups-action-button--secondary" href="{{ route('home') }}">
                            {{ __('views.invite.not_now') }}
                        </a>
                    </form>
                @endif
            </div>
        </main>
    </div>
</x-dynamic-layout>
