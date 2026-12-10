{{-- PLACEHOLDER T85 (backend). Vista real: T87 (frontend). Variables: $sessions (paginator, con questions_count) --}}
<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>Admin - Directos</title></head>
<body><h1>Directos</h1><a href="{{ route('admin.live.create') }}">Nueva</a>
<ul>@foreach ($sessions as $s)<li><a href="{{ route('admin.live.edit', $s) }}">{{ $s->title }} ({{ $s->code }}, {{ $s->status }}, {{ $s->questions_count }})</a></li>@endforeach</ul>
{{ $sessions->links() }}</body></html>
