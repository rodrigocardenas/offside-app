{{-- PLACEHOLDER T85 (backend). Vista real: T86 (frontend). Variables: $session (LiveSession), $user (User|null), $stateUrl, $joinUrl --}}
<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><title>{{ $session->title }}</title></head>
<body>
<h1>{{ $session->title }}</h1>
@if ($user)
    <div id="live-game" data-state-url="{{ $stateUrl }}" data-code="{{ $session->code }}">{{ $user->name }}</div>
@else
    <form method="POST" action="{{ $joinUrl }}">@csrf
        <input name="name" value="{{ old('name') }}" maxlength="30" required>
        @error('name')<p>{{ $message }}</p>@enderror
        <button type="submit">Jugar</button>
    </form>
@endif
</body></html>
