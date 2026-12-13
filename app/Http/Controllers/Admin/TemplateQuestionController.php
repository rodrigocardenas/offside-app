<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Competition;
use App\Models\TemplateQuestion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class TemplateQuestionController extends Controller
{
    /** C18: tipos que usa el generador de preguntas (HandlesQuestions). */
    public const TYPES = ['predictive', 'social'];

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $templateQuestions = TemplateQuestion::with('competition')->paginate(10);

        return view('admin.template-questions.index', compact('templateQuestions'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $competitions = Competition::all();

        return view('admin.template-questions.create', compact('competitions'));
    }

    /**
     * C18: reglas comunes de store/update (campos reales del modelo TemplateQuestion).
     */
    private function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:500'],
            'type' => ['required', Rule::in(self::TYPES)],
            'options' => ['exclude_unless:type,predictive', 'required', 'array', 'min:2', 'max:10'],
            'options.*.id' => ['nullable'],
            'options.*.text' => ['required', 'string', 'max:255'],
            'options.*.is_correct' => ['nullable'],
            'competition_id' => ['nullable', 'exists:competitions,id'],
            'is_featured' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'used_at' => ['nullable', 'boolean'],
        ];
    }

    /** Opciones normalizadas: solo las predictivas llevan opciones (las sociales se generan con el grupo). */
    private function normalizedOptions(array $validated): array
    {
        if ($validated['type'] !== 'predictive') {
            return [];
        }

        return collect($validated['options'])->values()->map(function (array $option) {
            $clean = ['text' => trim($option['text'])];
            if (isset($option['id']) && $option['id'] !== '') {
                $clean['id'] = $option['id'];
            }
            if (! empty($option['is_correct'])) {
                $clean['is_correct'] = true;
            }

            return $clean;
        })->all();
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate($this->rules());

        TemplateQuestion::create([
            'text' => $validated['text'],
            'type' => $validated['type'],
            'options' => $this->normalizedOptions($validated),
            'competition_id' => $validated['competition_id'] ?? null,
            'is_featured' => $request->boolean('is_featured'),
            'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
            'used_at' => $request->boolean('used_at') ? now() : null,
        ]);

        return redirect()->route('admin.template-questions.index')
            ->with('success', __('controllers.template_questions.created_successfully'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(TemplateQuestion $templateQuestion)
    {
        $competitions = Competition::all();

        return view('admin.template-questions.edit', compact('templateQuestion', 'competitions'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, TemplateQuestion $templateQuestion)
    {
        $validated = $request->validate($this->rules());

        try {
            $templateQuestion->update([
                'text' => $validated['text'],
                'type' => $validated['type'],
                'options' => $this->normalizedOptions($validated),
                'competition_id' => $validated['competition_id'] ?? null,
                'is_featured' => $request->boolean('is_featured'),
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : $templateQuestion->is_active,
                'used_at' => $request->boolean('used_at') ? ($templateQuestion->used_at ?? now()) : null,
            ]);

            return redirect()->route('admin.template-questions.index')
                ->with('success', __('controllers.template_questions.updated_successfully'));
        } catch (\Exception $e) {
            Log::error('Error al actualizar la plantilla de pregunta: '.$e->getMessage());

            return back()->with('error', __('controllers.template_questions.update_error'));
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(TemplateQuestion $templateQuestion)
    {
        try {
            $templateQuestion->delete();

            return redirect()->route('admin.template-questions.index')
                ->with('success', __('controllers.template_questions.deleted_successfully'));
        } catch (\Exception $e) {
            Log::error('Error al eliminar la plantilla de pregunta: '.$e->getMessage());

            return back()->with('error', __('controllers.template_questions.delete_error'));
        }
    }
}
