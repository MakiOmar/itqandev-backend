<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\PaginatesPublicListings;
use App\Http\Controllers\Controller;
use App\Http\Resources\PublicBlogPostResource;
use App\Models\BlogPost;
use App\Models\BlogPostTombstone;
use App\Services\Appearance\DynamicTagResolver;
use App\Services\Appearance\PageLayoutDocument;
use App\Services\Appearance\WidgetRegistry;
use App\Support\BuilderContentVersions;
use App\Support\CacheKey;
use App\Support\PublicCache;
use App\Support\TranslatableContentPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PublicBlogPostController extends Controller
{
    use PaginatesPublicListings;

    private const CACHE_TTL_SECONDS = 300;

    /** Translation columns that make a post count as written in a locale. */
    private const CONTENT_FIELDS = ['title', 'excerpt', 'content'];

    private const EAGER_LOADS = ['author:id,display_name', 'translations', 'seoMetas', 'media'];

    public function index(Request $request)
    {
        $filters = $request->validate($this->publicPagingRules());

        $perPage = (int) ($filters['per_page'] ?? 12);
        $page = (int) ($filters['page'] ?? 1);
        $present = TranslatableContentPresenter::requestedPresentationLocale($request);
        $cacheKey = CacheKey::versioned(BlogPost::class).':public:list:'.$perPage.':'.$page.':loc:'.($present ?? 'none');

        $payload = Cache::remember(
            $cacheKey,
            self::CACHE_TTL_SECONDS,
            fn () => $this->listPayload($request, $perPage, $page, $present),
        );

        return response()->json($payload);
    }

    public function show(Request $request, string $slug)
    {
        $slug = strtolower($slug);
        $present = TranslatableContentPresenter::requestedPresentationLocale($request);
        $cacheKey = CacheKey::versioned(BlogPost::class).':public:show:'.BuilderContentVersions::token()
            .':'.md5($slug).':loc:'.($present ?? 'none');

        $payload = PublicCache::rememberOrMissing(
            $cacheKey,
            self::CACHE_TTL_SECONDS,
            fn () => $this->showPayload($request, $slug, $present),
        );

        if ($payload === null) {
            abort(404);
        }

        if (isset($payload['__gone'])) {
            abort(410);
        }

        return response()->json($payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function listPayload(Request $request, int $perPage, int $page, ?string $present): array
    {
        $query = BlogPost::query()
            ->with(self::EAGER_LOADS)
            ->publiclyVisible()
            ->orderByRaw('COALESCE(blog_posts.published_at, blog_posts.created_at) DESC')
            ->orderByDesc('id');

        TranslatableContentPresenter::scopeQueryForPresentationLocale($query, $present, self::CONTENT_FIELDS);

        return $this->presentPublicPage(
            $request,
            $query->paginate($perPage, ['*'], 'page', $page),
            $present,
            static fn (BlogPost $post, string $locale) => TranslatableContentPresenter::applyBlogPost($post, $locale),
            static fn (BlogPost $post, string $locale) => TranslatableContentPresenter::hasBlogPostContentForLocale($post, $locale),
            PublicBlogPostResource::class,
        );
    }

    /**
     * @return array<string, mixed>|null Null when the slug was never a post (cached 404). `__gone` when it was deleted (cached 410).
     */
    private function showPayload(Request $request, string $slug, ?string $present): ?array
    {
        $post = BlogPost::query()
            ->with(self::EAGER_LOADS)
            ->where('slug', $slug)
            ->publiclyVisible()
            ->first();

        if (! $post instanceof BlogPost) {
            if (BlogPostTombstone::query()->where('slug', $slug)->exists()) {
                return ['__gone' => true];
            }

            return null;
        }

        if ($present) {
            TranslatableContentPresenter::applyBlogPost($post, $present);
            if (! TranslatableContentPresenter::hasBlogPostContentForLocale($post, $present)) {
                return null;
            }
        }

        $payload = (new PublicBlogPostResource($post))->response($request)->getData(true);
        if (! is_array($payload) || ! isset($payload['data']) || ! is_array($payload['data'])) {
            return $payload;
        }

        $sections = PageLayoutDocument::presentPublicForPages(
            is_array($post->sections) ? $post->sections : [],
            $present,
            DynamicTagResolver::payloadFromModel($post, 'blog_post', $present),
        );
        $payload['data']['sections'] = $sections;
        $payload['data']['canonical_query'] = WidgetRegistry::canonicalQueryKeys($sections);

        return $payload;
    }
}
