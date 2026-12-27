<?php

namespace App\Http\Requests\Concerns;

use App\Models\AppMedia;
use App\Models\BlogPost;
use App\Support\FeatureModules;
use App\Support\UniqueContentSlug;
use Carbon\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

trait ValidatesBlogPostPayload
{
    protected function prepareBlogPostPayload(?int $ignoreId = null): void
    {
        if ($ignoreId === null || $this->exists('slug')) {
            $source = $this->input('slug');
            $source = is_scalar($source) ? trim((string) $source) : '';
            if ($source === '') {
                $title = $this->input('title');
                $source = is_scalar($title) ? trim((string) $title) : '';
            }

            $this->merge(['slug' => UniqueContentSlug::fromSource(BlogPost::class, $source, $ignoreId)]);
        }
    }

    /**
     * Validated payload with `published_at` converted to the app timezone,
     * which Eloquent's datetime cast does not do on its own.
     *
     * @return array<string, mixed>
     */
    public function blogPostData(): array
    {
        $data = $this->validated();

        if (! empty($data['published_at'])) {
            $timezone = (string) config('app.timezone');
            $data['published_at'] = Carbon::parse($data['published_at'], $timezone)->setTimezone($timezone);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    protected function blogPostRules(): array
    {
        return [
            'excerpt' => ['nullable', 'string', 'max:1024'],
            'content' => ['nullable', 'string'],
            'sections' => ['nullable', 'array'],
            'featured' => ['boolean'],
            'published_at' => ['nullable', 'date'],
            'content_locale' => ['nullable', 'string', 'max:16'],
            'translations' => ['nullable', 'array'],
            'translations.*.locale' => ['required', 'string', 'max:16'],
            'translations.*.title' => ['nullable', 'string', 'max:255'],
            'translations.*.excerpt' => ['nullable', 'string', 'max:1024'],
            'translations.*.content' => ['nullable', 'string'],
            'header_layout_id' => ['nullable', 'integer'],
            'footer_layout_id' => ['nullable', 'integer'],
            'featured_image_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('media', 'id')->where(fn ($q) => $q->where('mime_type', 'like', 'image/%')),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $known = array_keys($validator->getRules());
            $body = array_keys($this->getInputSource()->all() + $this->allFiles());

            foreach (array_diff($body, $known, ['_method', '_token']) as $key) {
                $validator->errors()->add((string) $key, "The {$key} field is not accepted.");
            }

            if ($this->exists('featured_image_id')
                && (! FeatureModules::enabled('media') || ! $this->user()?->can('viewAny', AppMedia::class))) {
                $validator->errors()->add('featured_image_id', 'Media library access is required to change the featured image.');
            }
        });
    }
}
