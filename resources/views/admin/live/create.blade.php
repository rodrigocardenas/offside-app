{{-- PLACEHOLDER T85 (backend). Vista real: T87 (frontend). Variables: $session (nueva), $communityPosts (CommunityPost type=live: id, title, live_starts_at) --}}
<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>Admin - Nuevo directo</title></head>
<body><form method="POST" action="{{ route('admin.live.store') }}">@csrf
<input name="title" maxlength="120" required><input type="datetime-local" name="starts_at">
<select name="community_post_id"><option value="">-</option>@foreach ($communityPosts as $p)<option value="{{ $p->id }}">{{ $p->title }}</option>@endforeach</select>
<button>Crear</button></form></body></html>
