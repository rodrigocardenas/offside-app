@extends('layouts.admin')

@section('admin-title', 'Nueva plantilla')

@section('content')
<div class="ad-legacy py-6 text-white">
    <div class="mx-auto flex max-w-3xl flex-col gap-6 px-6">
        <header>
            <a href="{{ route('admin.template-questions.index') }}" class="mb-4 inline-flex items-center gap-2 text-amber-400 hover:text-amber-300">
                <i class="fas fa-arrow-left" aria-hidden="true"></i> Volver a Plantillas
            </a>
            <p class="text-xs font-semibold uppercase tracking-[0.35em] text-amber-300">Nueva plantilla</p>
            <h1 class="mt-3 text-3xl font-semibold">Crear plantilla de pregunta</h1>
            <p class="mt-2 text-base text-slate-400">Define una plantilla reutilizable para las preguntas de partidos.</p>
        </header>

        @include('admin.template-questions.partials.form', [
            'action' => route('admin.template-questions.store'),
            'method' => 'POST',
            'template' => null,
            'submitLabel' => 'Crear plantilla',
        ])
    </div>
</div>
@endsection
