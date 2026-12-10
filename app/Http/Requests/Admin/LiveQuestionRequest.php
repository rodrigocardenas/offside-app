<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * C15: pregunta del Desafio en vivo. options = lista de 2-4 textos (las claves a-d se asignan
 * en orden); tambien acepta [{key,label}] y usa solo label.
 */
class LiveQuestionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->is_admin;
    }

    protected function prepareForValidation(): void
    {
        $options = $this->input('options');
        if (is_array($options)) {
            $options = array_values(array_filter(
                array_map(fn ($o) => is_array($o) ? ($o['label'] ?? null) : $o, $options),
                fn ($label) => is_string($label) && trim($label) !== ''
            ));
            $this->merge(['options' => $options]);
        }

        if ($this->has('correct_key')) {
            $key = $this->input('correct_key');
            $this->merge(['correct_key' => is_string($key) && trim($key) !== '' ? strtolower(trim($key)) : null]);
        }
    }

    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:140'],
            'options' => ['required', 'array', 'min:2', 'max:4'],
            'options.*' => ['required', 'string', 'max:60'],
            'duration_s' => ['nullable', 'integer', 'min:5', 'max:120'],
            'position' => ['nullable', 'integer', 'min:1', 'max:999'],
            // C15 Enmienda 1: respuesta fijada al preparar (trivia) y revelado automatico.
            'correct_key' => ['nullable', 'string', 'in:a,b,c,d', function (string $attribute, $value, \Closure $fail) {
                $count = is_array($this->input('options')) ? count($this->input('options')) : 0;
                if ($value !== null && array_search($value, ['a', 'b', 'c', 'd'], true) >= $count) {
                    $fail(__('controllers.live.invalid_option'));
                }
            }],
            'auto_reveal' => ['nullable', 'boolean'],
        ];
    }
}
