<?php

namespace App\Http\Requests\Admin;

use App\Models\CommunityPost;
use App\Support\CommunityEmbed;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * C14: alta y edicion de publicaciones de Comunidad (admin).
 */
class CommunityPostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->is_admin;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'embed_url' => is_string($this->embed_url) ? trim($this->embed_url) ?: null : $this->embed_url,
            'source_url' => is_string($this->source_url) ? trim($this->source_url) ?: null : $this->source_url,
            'is_pinned' => $this->boolean('is_pinned'),
            'remove_image' => $this->boolean('remove_image'),
        ]);
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(CommunityPost::TYPES)],
            'title' => ['required', 'string', 'max:120'],
            'body' => ['nullable', 'string', 'max:5000'],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,webp', 'max:10240'],
            'remove_image' => ['boolean'],
            'embed_url' => [
                Rule::requiredIf($this->input('type') === 'clip'),
                'nullable', 'string', 'max:500',
                function (string $attribute, $value, \Closure $fail) {
                    if ($value !== null && ! CommunityEmbed::isValid($value)) {
                        $fail(__('controllers.community.invalid_embed_url'));
                    }
                },
            ],
            'source_name' => ['nullable', 'string', 'max:120', 'required_with:source_url'],
            'source_url' => ['nullable', 'string', 'max:500', 'url:https', 'required_with:source_name'],
            'live_starts_at' => [Rule::requiredIf($this->input('type') === 'live'), 'nullable', 'date'],
            'status' => ['required', Rule::in(CommunityPost::STATUSES)],
            'is_pinned' => ['boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'embed_url.required' => __('controllers.community.embed_required'),
        ];
    }
}
