<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ExportsImportsTranslatableContent;
use App\Http\Controllers\Api\Concerns\PreparesUniqueContentSlug;
use App\Http\Controllers\Controller;
use App\Models\BlogPost;
use App\Services\Appearance\BuilderRevisionService;
use App\Services\Appearance\PageLayoutDocument;
use App\Support\CacheKey;
use App\Support\ContentExportEnvelope;
use App\Services\HtmlSanitizerService;
use App\Support\SiteLanguages;
use App\Support\TranslatableContentPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class BlogPostController extends Controller
{
    use ExportsImportsTranslatableContent;
    use PreparesUniqueContentSlug;

    protected function exportImportEntity(): string
    {
        return ContentExportEnvelope::ENTITY_BLOG_POSTS;
    }

    protected function exportImportPolicyModel(): string
    {
        return BlogPost::class;
    }

    public function __construct(
        protected HtmlSanitizerService $sanitizer
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', BlogPost::class);

        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'in:draft,published,archived'],
            'featured' => ['sometimes', 'in:0,1,true,false'],
            'author_id' => ['sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        ksort($filters);

        $present = TranslatableContentPresenter::requestedPresentationLocale($request);
        $cacheKey = CacheKey::versioned(BlogPost::class).':admin:list:'.md5(json_encode($filters)).':loc:'.($present ?? 'none');

        $payload = Cache::remember($cacheKey, now()->addMinutes(30), function () use ($request, $filters, $present) {
            $query = BlogPost::with('author:id,name,email,display_name', 'translations', 'seoMetas');

            if (isset($filters['status'])) {
                $query->where('status', $filters['status']);
            }

            if (isset($filters['featured'])) {
                $query->where('featured', $request->boolean('featured'));
            }

            if (isset($filters['author_id'])) {
                $query->where('author_id', (int) $filters['author_id']);
            }

            if ($present) {
                TranslatableContentPresenter::scopeQueryForPresentationLocale($query, $present, ['title', 'excerpt', 'content']);
            }

            $paginator = $query->orderBy('created_at', 'desc')->paginate(20);

            if ($present) {
                $paginator->setCollection(
                    $paginator->getCollection()
                        ->each(fn (BlogPost $post) => TranslatableContentPresenter::applyBlogPost($post, $present))
                        ->filter(fn (BlogPost $post) => TranslatableContentPresenter::hasBlogPostContentForLocale($post, $present))
                        ->values()
                );
            }

            return $paginator->toArray();
        });

        return response()->json($payload);
    }

    public function store(Request $request)
    {
        $this->authorize('create', BlogPost::class);

        $this->mergeUniqueContentSlug($request, BlogPost::class, 'title');

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'unique:blog_posts,slug'],
            'excerpt' => ['nullable', 'string', 'max:1024'],
            'content' => ['nullable', 'string'],
            'sections' => ['nullable', 'array'],
            'status' => ['required', 'string', 'in:draft,published,archived'],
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
        ]);

        $translations = $data['translations'] ?? null;
        unset($data['translations']);
        $data = app(\App\Services\Appearance\ChromeLayoutService::class)->applyAssignmentFields($data);

        $data['content_locale'] = SiteLanguages::normalizeContentLocale($data['content_locale'] ?? null);
        $data['sections'] = PageLayoutDocument::normalizeSectionsForPages($data['sections'] ?? []);

        if (isset($data['content'])) {
            $data['content'] = $this->sanitizer->sanitize((string) $data['content']);
        }
        if (isset($data['excerpt'])) {
            $data['excerpt'] = $this->sanitizer->stripAll((string) $data['excerpt']);
        }

        $data['author_id'] = $request->user()->id;

        $post = BlogPost::create($data);

        if (is_array($translations)) {
            $this->syncBlogPostTranslations($post, $translations);
        }

        $post->load('author:id,name,email,display_name', 'translations');

        return response()->json($post, 201);
    }

    public function show(BlogPost $blogPost)
    {
        $this->authorize('view', $blogPost);

        $blogPost->load('author:id,name,email,display_name', 'seoMetas', 'translations');

        return response()->json($blogPost);
    }

    public function update(Request $request, BlogPost $blogPost)
    {
        $this->authorize('update', $blogPost);

        $this->mergeUniqueContentSlug($request, BlogPost::class, 'title', (int) $blogPost->id, true);

        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', \Illuminate\Validation\Rule::unique('blog_posts')->ignore($blogPost->id)],
            'excerpt' => ['nullable', 'string', 'max:1024'],
            'content' => ['nullable', 'string'],
            'sections' => ['nullable', 'array'],
            'status' => ['sometimes', 'required', 'string', 'in:draft,published,archived'],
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
        ]);

        $translations = $data['translations'] ?? null;
        unset($data['translations']);
        $data = app(\App\Services\Appearance\ChromeLayoutService::class)->applyAssignmentFields($data);

        if (array_key_exists('content_locale', $data)) {
            $data['content_locale'] = SiteLanguages::normalizeContentLocale($data['content_locale'] ?? null);
        }

        if (array_key_exists('sections', $data)) {
            $priorSections = is_array($blogPost->sections) ? $blogPost->sections : [];
            BuilderRevisionService::snapshot($blogPost, [
                'document_version' => PageLayoutDocument::DOCUMENT_VERSION,
                'sections' => $priorSections,
            ]);
            $data['sections'] = PageLayoutDocument::normalizeSectionsForPages($data['sections'] ?? []);
        }

        if (array_key_exists('content', $data) && $data['content'] !== null) {
            $data['content'] = $this->sanitizer->sanitize((string) $data['content']);
        }
        if (array_key_exists('excerpt', $data) && $data['excerpt'] !== null) {
            $data['excerpt'] = $this->sanitizer->stripAll((string) $data['excerpt']);
        }

        $blogPost->update($data);

        if (is_array($translations)) {
            $this->syncBlogPostTranslations($blogPost, $translations);
        }

        return response()->json($blogPost->load(['author:id,name,email,display_name', 'translations', 'seoMetas']));
    }

    public function destroy(BlogPost $blogPost)
    {
        $this->authorize('delete', $blogPost);

        $blogPost->delete();

        return response()->noContent();
    }

    /**
     * @param  array<int, array<string, mixed>>  $translations
     */
    private function syncBlogPostTranslations(BlogPost $post, array $translations): void
    {
        $post->refresh();
        $secondaryCodes = SiteLanguages::secondaryLocaleCodesForContent($post->content_locale);
        if ($secondaryCodes === []) {
            return;
        }
        $allowed = array_flip($secondaryCodes);
        $post->translations()->whereNotIn('locale', array_keys($allowed))->delete();

        foreach ($translations as $row) {
            if (! is_array($row)) {
                continue;
            }
            $locale = strtolower(trim((string) ($row['locale'] ?? '')));
            if ($locale === '' || ! isset($allowed[$locale])) {
                continue;
            }

            $title = isset($row['title']) ? trim((string) $row['title']) : '';
            $excerpt = isset($row['excerpt']) ? trim((string) $row['excerpt']) : '';
            $content = isset($row['content']) ? trim((string) $row['content']) : '';

            if ($title === '' && $excerpt === '' && $content === '') {
                $post->translations()->where('locale', $locale)->delete();

                continue;
            }

            $post->translations()->updateOrCreate(
                ['locale' => $locale],
                [
                    'title' => $title !== '' ? $title : null,
                    'excerpt' => $excerpt !== '' ? $this->sanitizer->stripAll($excerpt) : null,
                    'content' => $content !== '' ? $this->sanitizer->sanitize($content) : null,
                ]
            );
        }

        // Mass deletes above skip BlogPostTranslation events.
        CacheKey::bump(BlogPost::class);
    }
}
