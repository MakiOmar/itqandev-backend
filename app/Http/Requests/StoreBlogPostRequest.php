<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesBlogPostPayload;
use App\Models\BlogPost;
use Illuminate\Foundation\Http\FormRequest;

class StoreBlogPostRequest extends FormRequest
{
    use ValidatesBlogPostPayload;

    public function authorize(): bool
    {
        return $this->user()?->can('create', BlogPost::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->prepareBlogPostPayload();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'unique:blog_posts,slug'],
            'status' => ['required', 'string', 'in:draft,published,archived'],
            ...$this->blogPostRules(),
        ];
    }
}
