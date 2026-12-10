<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** C15: alta/edicion de una sesion del Desafio en vivo (admin). */
class LiveSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->is_admin;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'starts_at' => ['nullable', 'date'],
            'community_post_id' => ['nullable', 'integer', 'exists:community_posts,id'],
        ];
    }
}
