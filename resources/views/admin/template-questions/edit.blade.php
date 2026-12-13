@extends('layouts.admin')

@section('admin-title', 'Editar plantilla')

@section('content')
<div class="ad-legacy py-6 text-white">
    <div class="mx-auto flex max-w-3xl flex-col gap-6 px-6">
        <header>
            <a href="{{ route('admin.template-questions.index') }}" class="mb-4 inline-flex items-center gap-2 text-amber-400 hover:text-amber-300">
                <i class="fas fa-arrow-left" aria-hidden="true"></i> Volver a Plantillas
            </a>
            <p class="text-xs font-semibold uppercase tracking-[0.35em] text-amber-300">Administración</p>
            <h1 class="mt-3 text-3xl font-semibold">Editar plantilla de pregunta</h1>
        </header>

        @if (session('success'))
            <div class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-emerald-200" role="status">{{ session('success') }}</div>
        @endif

        @include('admin.template-questions.partials.form', [
            'action' => route('admin.template-questions.update', $templateQuestion),
            'method' => 'PUT',
            'template' => $templateQuestion,
            'submitLabel' => 'Actualizar plantilla',
        ])
    </div>
</div>
@endsection
