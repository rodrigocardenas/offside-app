@props([
    'user',
    'size' => 'small', // small, medium, large
    'showName' => false,
    'href' => null,
    'class' => '',
    'imgClass' => 'w-10 h-10 rounded-full object-cover'
])

@php
    // Get avatar URL from user model
    $avatarUrl = $user->getAvatarUrl($size);
    $srcset = $user->avatar_provider === 'cloudflare' ? $user->getAvatarSrcset() : '';
    
    // Size mapping
    $sizeMap = [
        'small' => 'w-10 h-10',
        'medium' => 'w-16 h-16',
        'large' => 'w-24 h-24',
    ];
    
    $defaultImgClass = $sizeMap[$size] ?? $sizeMap['small'];
    $finalImgClass = $imgClass ?: ($defaultImgClass . ' rounded-full object-cover');

    // Fallback de iniciales: .avatar-initials lleva el estilo (resources/css/components.css).
    // Las clases de tamano por defecto no se aplican para que no pisen --avatar-size;
    // un imgClass personalizado (p. ej. profile-avatar) si se conserva.
    $initialsSizeMap = [
        'small' => '40px',
        'medium' => '64px',
        'large' => '96px',
    ];
    $initialsSize = $initialsSizeMap[$size] ?? $initialsSizeMap['small'];
    $initialsClass = $imgClass === 'w-10 h-10 rounded-full object-cover' ? '' : $imgClass;
    $initial = mb_strtoupper(mb_substr(trim((string) $user->name), 0, 1, 'UTF-8'), 'UTF-8') ?: '?';
@endphp

@if($href)
    <a href="{{ $href }}" class="inline-flex items-center gap-2 {{ $class }}">
        @if($user->avatar)
            <img 
                src="{{ $avatarUrl }}"
                @if($srcset) srcset="{{ $srcset }}" @endif
                alt="{{ $user->name }}"
                class="{{ $finalImgClass }}"
                loading="lazy"
            >
        @else
            <div class="avatar-initials {{ $initialsClass }}" style="--avatar-size: {{ $initialsSize }};" role="img" aria-label="{{ $user->name }}">
                {{ $initial }}
            </div>
        @endif
        
        @if($showName)
            <span class="text-sm font-medium text-gray-900 dark:text-white">{{ $user->name }}</span>
        @endif
    </a>
@else
    <div class="inline-flex items-center gap-2 {{ $class }}">
        @if($user->avatar)
            <img 
                src="{{ $avatarUrl }}"
                @if($srcset) srcset="{{ $srcset }}" @endif
                alt="{{ $user->name }}"
                class="{{ $finalImgClass }}"
                loading="lazy"
            >
        @else
            <div class="avatar-initials {{ $initialsClass }}" style="--avatar-size: {{ $initialsSize }};" role="img" aria-label="{{ $user->name }}">
                {{ $initial }}
            </div>
        @endif
        
        @if($showName)
            <span class="text-sm font-medium text-gray-900 dark:text-white">{{ $user->name }}</span>
        @endif
    </div>
@endif
