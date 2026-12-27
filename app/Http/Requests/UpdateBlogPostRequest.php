<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesBlogPostPayload;
use App\Models\BlogPost;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBlogPostRequest extends FormRequest
{
    use ValidatesBlogPostPayload;

    public function authorize(): bool
    {
        $post = $this->route('blog_post');

        return $post instanceof BlogPost && ($this->user()?->can('update', $post) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $this->prepareBlogPostPayload((int) $this->route('blog_post')->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('blog_posts')->ignore($this->route('blog_post')->id)],
            'status' => ['sometimes', 'required', 'string', 'in:draft,published,archived'],
            ...$this->blogPostRules(),
        ];
    }
}
