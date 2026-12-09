<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // C13: las cuentas "solo nombre" (email ficticio) no inventan un email aqui: se ignora
            // (si no, podrian quedarse el email de otra persona y recibir su login con Google).
            'email' => $this->user()->hasPlaceholderEmail()
                ? ['exclude']
                : ['required', 'string', 'email', 'max:255', Rule::unique('users')->ignore($this->user()->id)],
            'avatar' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:102400'],
            'favorite_competition_id' => ['nullable', 'exists:competitions,id'],
            'favorite_club_id' => ['nullable', 'exists:teams,id'],
            'favorite_national_team_id' => ['nullable', 'exists:teams,id'],
            // 'theme' => ['required', 'string', 'in:light,dark'],
        ];
    }
}
