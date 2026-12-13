{{--
    T104 (C18): formulario unico de plantillas (create y edit).
    Variables: $action, $method ('POST'|'PUT'), $template (TemplateQuestion|null), $competitions, $submitLabel.
    Campos: text, type (predictive|social), options[i][text|is_correct|id], competition_id (opcional), is_featured, used_at.
--}}
@php
    $template = $template ?? null;
    $type = old('type', $template->type ?? 'predictive');
    $oldOptions = old('options', $template?->options ?? []);
    $oldOptions = is_array($oldOptions) ? array_values($oldOptions) : [];
    if ($type === 'predictive' && count($oldOptions) < 2) {
        $oldOptions = array_pad($oldOptions, 2, ['text' => '']);
    }
    $field = 'w-full rounded-lg border border-slate-700 bg-slate-900/60 px-3 py-2 text-white focus:border-amber-400 focus:outline-none';
@endphp

@if ($errors->any())
    <div class="rounded-lg border border-red-500/40 bg-red-500/10 px-4 py-3 text-red-200" role="alert">
        <p class="font-semibold">Revisa el formulario</p>
        <ul class="mt-2 list-disc pl-5 text-sm">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<form action="{{ $action }}" method="POST" class="space-y-6" id="template-form">
    @csrf
    @if ($method !== 'POST') @method($method) @endif

    <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-6">
        <label for="text" class="mb-2 block text-sm font-semibold text-white">Texto de la plantilla *</label>
        <textarea id="text" name="text" rows="3" maxlength="500" required class="{{ $field }}" placeholder="Ej: ¿Quién ganará entre @{{home_team}} y @{{away_team}}?">{{ old('text', $template->text ?? '') }}</textarea>
        <p class="mt-2 text-xs text-slate-400">Máx. 500 caracteres. Puedes usar <code>@{{home_team}}</code> y <code>@{{away_team}}</code>.</p>
        @error('text')<p class="mt-2 text-sm text-rose-400">{{ $message }}</p>@enderror
    </div>

    <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-6">
        <label for="type" class="mb-2 block text-sm font-semibold text-white">Tipo *</label>
        <select id="type" name="type" required class="{{ $field }}">
            <option value="predictive" @selected($type === 'predictive')>Predictiva (con opciones)</option>
            <option value="social" @selected($type === 'social')>Social (opciones = miembros del grupo)</option>
        </select>
        @error('type')<p class="mt-2 text-sm text-rose-400">{{ $message }}</p>@enderror
    </div>

    <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-6" id="options-section" @if ($type !== 'predictive') hidden @endif>
        <div class="mb-2 flex items-center justify-between gap-3">
            <span class="block text-sm font-semibold text-white">Opciones * <span class="font-normal text-slate-400">(2 a 10)</span></span>
            <button type="button" id="add-option-btn" class="inline-flex items-center rounded-lg bg-amber-500/90 px-3 py-2 text-sm font-semibold text-white hover:bg-amber-400">
                <i class="fas fa-plus mr-1" aria-hidden="true"></i> Añadir opción
            </button>
        </div>
        <div id="options-container" class="space-y-2">
            @foreach ($oldOptions as $i => $option)
                <div class="option-item flex flex-wrap items-center gap-2">
                    <input type="hidden" name="options[{{ $i }}][id]" value="{{ $option['id'] ?? '' }}" @disabled(empty($option['id']))>
                    <input type="text" name="options[{{ $i }}][text]" value="{{ $option['text'] ?? '' }}" maxlength="255" placeholder="Texto de la opción (admite @{{home_team}} / @{{away_team}})" class="{{ $field }} min-w-0 flex-1" aria-label="Texto de la opción">
                    <label class="flex items-center gap-2 text-sm text-slate-300">
                        <input type="checkbox" name="options[{{ $i }}][is_correct]" value="1" class="rounded border-slate-600 bg-slate-900/60 text-amber-500" @checked(!empty($option['is_correct']))>
                        Correcta
                    </label>
                    <button type="button" class="remove-option px-2 text-red-400 hover:text-red-300" aria-label="Quitar opción"><i class="fas fa-xmark" aria-hidden="true"></i></button>
                </div>
            @endforeach
        </div>
        @error('options')<p class="mt-2 text-sm text-rose-400">{{ $message }}</p>@enderror
        @error('options.*.text')<p class="mt-2 text-sm text-rose-400">{{ $message }}</p>@enderror
    </div>
    <p class="text-xs text-slate-400" id="social-hint" @if ($type === 'predictive') hidden @endif>
        En las preguntas sociales las opciones se generan con los integrantes del grupo.
    </p>

    <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-6">
        <label for="competition_id" class="mb-2 block text-sm font-semibold text-white">Competición <span class="font-normal text-slate-400">(opcional)</span></label>
        <select id="competition_id" name="competition_id" class="{{ $field }}">
            <option value="">Sin competición</option>
            @foreach ($competitions as $competition)
                <option value="{{ $competition->id }}" @selected((string) old('competition_id', $template->competition_id ?? '') === (string) $competition->id)>{{ $competition->name }}</option>
            @endforeach
        </select>
        @error('competition_id')<p class="mt-2 text-sm text-rose-400">{{ $message }}</p>@enderror
    </div>

    <div class="space-y-3 rounded-2xl border border-slate-800 bg-slate-900/60 p-6">
        <label class="flex items-center gap-3 text-sm text-slate-300">
            <input type="checkbox" name="is_featured" value="1" class="rounded border-slate-600 bg-slate-900/60 text-amber-500" @checked(old('is_featured', $template->is_featured ?? false))>
            Pregunta destacada
        </label>
        @if ($template)
            <label class="flex items-center gap-3 text-sm text-slate-300">
                <input type="checkbox" name="used_at" value="1" class="rounded border-slate-600 bg-slate-900/60 text-amber-500" @checked(old('used_at', $template->used_at))>
                Ya utilizada
            </label>
        @endif
    </div>

    <div class="flex items-center justify-end gap-3">
        <a href="{{ route('admin.template-questions.index') }}" class="rounded-lg border border-slate-600 px-4 py-2 text-sm text-slate-300 hover:border-slate-500">Cancelar</a>
        <button type="submit" class="inline-flex items-center rounded-lg bg-amber-500/90 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-400">
            <i class="fas fa-save mr-2" aria-hidden="true"></i>{{ $submitLabel }}
        </button>
    </div>
</form>

<script>
    (function () {
        var type = document.getElementById('type');
        var section = document.getElementById('options-section');
        var hint = document.getElementById('social-hint');
        var container = document.getElementById('options-container');
        var MAX = 10;
        var next = container.querySelectorAll('.option-item').length;

        function items() { return container.querySelectorAll('.option-item'); }

        function sync() {
            var predictive = type.value === 'predictive';
            section.hidden = !predictive;
            hint.hidden = predictive;
            // Con "social" las opciones no se envian (el backend las ignora)
            container.querySelectorAll('input').forEach(function (el) { el.disabled = !predictive || (el.type === 'hidden' && !el.value); });
            document.getElementById('add-option-btn').disabled = items().length >= MAX;
            if (predictive) {
                while (items().length < 2) { add(); }
            }
        }

        function add() {
            if (items().length >= MAX) { return; }
            var i = next++;
            var div = document.createElement('div');
            div.className = 'option-item flex flex-wrap items-center gap-2';
            div.innerHTML =
                '<input type="text" name="options[' + i + '][text]" maxlength="255" placeholder="Texto de la opción" class="{{ $field }} min-w-0 flex-1" aria-label="Texto de la opción">' +
                '<label class="flex items-center gap-2 text-sm text-slate-300"><input type="checkbox" name="options[' + i + '][is_correct]" value="1" class="rounded border-slate-600 bg-slate-900/60 text-amber-500"> Correcta</label>' +
                '<button type="button" class="remove-option px-2 text-red-400 hover:text-red-300" aria-label="Quitar opción"><i class="fas fa-xmark" aria-hidden="true"></i></button>';
            container.appendChild(div);
            document.getElementById('add-option-btn').disabled = items().length >= MAX;
        }

        container.addEventListener('click', function (event) {
            var button = event.target.closest('.remove-option');
            if (button && items().length > 2) {
                button.closest('.option-item').remove();
                document.getElementById('add-option-btn').disabled = false;
            }
        });
        document.getElementById('add-option-btn').addEventListener('click', add);
        type.addEventListener('change', sync);
        sync();
    })();
</script>
