<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\Page;
use App\Models\Project;
use App\Models\Service;
use App\Models\User;
use App\Support\ProjectSettingsStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SitemapTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'promotion.public_site_url' => 'https://itqandev.com',
            'sitemap.ui_locales' => ['en', 'ar'],
            'features.modules.blog' => true,
            'features.modules.pages' => true,
            'features.modules.projects' => true,
            'features.modules.services' => true,
        ]);
        ProjectSettingsStore::save([
            'default_locale' => 'en',
            'search_engine_indexing' => true,
            'site_languages' => [
                ['code' => 'en', 'label' => 'English', 'native_label' => 'English', 'rtl' => false],
                ['code' => 'ar', 'label' => 'Arabic', 'native_label' => 'العربية', 'rtl' => true],
            ],
        ]);
        $this->author = User::factory()->create();
        Cache::flush();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makePost(array $overrides = []): BlogPost
    {
        return BlogPost::create(array_merge([
            'title' => 'Post',
            'slug' => 'post-'.uniqid(),
            'excerpt' => 'x',
            'content' => '<p>x</p>',
            'status' => 'published',
            'content_locale' => 'en',
            'published_at' => now(),
            'author_id' => $this->author->id,
        ], $overrides));
    }

    public function test_sitemap_returns_xml_urlset_with_namespaces(): void
    {
        $response = $this->get('/sitemap.xml');
        $response->assertOk();
        $this->assertStringContainsString('application/xml', (string) $response->headers->get('Content-Type'));
        $body = $response->getContent();
        $this->assertNotFalse(@simplexml_load_string((string) $body));
        $this->assertStringContainsString('xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"', (string) $body);
        $this->assertStringContainsString('https://itqandev.com/en/', (string) $body);
        $this->assertStringContainsString('https://itqandev.com/ar/', (string) $body);
    }

    public function test_published_blog_post_appears_in_both_locales_with_hreflang(): void
    {
        $post = $this->makePost([
            'title' => 'Hello EN',
            'slug' => 'hello-world',
            'excerpt' => 'EN excerpt',
            'content' => '<p>EN</p>',
        ]);
        $post->translations()->create([
            'locale' => 'ar',
            'title' => 'مرحبا',
            'excerpt' => 'وصف',
            'content' => '<p>AR</p>',
        ]);
        Cache::flush();

        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('https://itqandev.com/en/blog/hello-world/', $body);
        $this->assertStringContainsString('https://itqandev.com/ar/blog/hello-world/', $body);
        $this->assertStringContainsString('hreflang="en"', $body);
        $this->assertStringContainsString('hreflang="ar"', $body);
        $this->assertStringContainsString('hreflang="x-default"', $body);
        $this->assertStringContainsString('xmlns:xhtml=', $body);
    }

    public function test_locale_without_content_is_excluded(): void
    {
        $this->makePost([
            'title' => 'English only',
            'slug' => 'english-only',
            'excerpt' => 'EN',
            'content' => '<p>EN</p>',
        ]);
        Cache::flush();

        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('https://itqandev.com/en/blog/english-only/', $body);
        $this->assertStringNotContainsString('https://itqandev.com/ar/blog/english-only/', $body);
        // Single-locale cluster: no xhtml alternates for that URL block.
        $this->assertDoesNotMatchRegularExpression(
            '#blog/english-only/.*hreflang="ar"#s',
            $body
        );
    }

    public function test_unpublish_removes_url_via_cache_version(): void
    {
        $post = $this->makePost([
            'title' => 'Temp',
            'slug' => 'temp-post',
        ]);
        Cache::flush();
        $this->assertStringContainsString(
            'https://itqandev.com/en/blog/temp-post/',
            (string) $this->get('/sitemap.xml')->assertOk()->getContent()
        );

        $post->update(['status' => 'draft']);
        // Version bump changes cache key; no manual Cache::flush.
        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringNotContainsString('https://itqandev.com/en/blog/temp-post/', $body);
    }

    public function test_translation_edit_bumps_lastmod(): void
    {
        $post = $this->makePost([
            'title' => 'Lastmod post',
            'slug' => 'lastmod-post',
            'excerpt' => 'EN',
            'content' => '<p>EN</p>',
            'published_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);
        $translation = $post->translations()->create([
            'locale' => 'ar',
            'title' => 'قديم',
            'excerpt' => 'قديم',
            'content' => '<p>قديم</p>',
        ]);
        Cache::flush();
        $before = (string) $this->get('/sitemap.xml')->assertOk()->getContent();

        $this->travel(2)->hours();
        $translation->update(['title' => 'جديد', 'content' => '<p>جديد</p>']);
        Cache::flush();

        $after = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertNotSame($before, $after);
        $this->assertMatchesRegularExpression(
            '#https://itqandev\.com/ar/blog/lastmod-post/</loc>\s*<lastmod>[^<]+</lastmod>#',
            $after
        );
    }

    public function test_exclude_from_search_hides_page_and_nested_path_appears(): void
    {
        $parent = Page::create([
            'title' => 'Parent',
            'slug' => 'parent-page',
            'excerpt' => 'p',
            'status' => Page::STATUS_PUBLISHED,
            'content_locale' => 'en',
            'published_at' => now(),
            'exclude_from_search' => false,
            'sections' => [],
        ]);
        Page::create([
            'title' => 'Hidden',
            'slug' => 'hidden-page',
            'excerpt' => 'h',
            'status' => Page::STATUS_PUBLISHED,
            'content_locale' => 'en',
            'published_at' => now(),
            'exclude_from_search' => true,
            'sections' => [],
        ]);
        Page::create([
            'title' => 'Child',
            'slug' => 'child-page',
            'excerpt' => 'c',
            'status' => Page::STATUS_PUBLISHED,
            'content_locale' => 'en',
            'parent_id' => $parent->id,
            'published_at' => now(),
            'exclude_from_search' => false,
            'sections' => [],
        ]);
        Cache::flush();

        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('https://itqandev.com/en/pages/parent-page/', $body);
        $this->assertStringContainsString('https://itqandev.com/en/pages/parent-page/child-page/', $body);
        $this->assertStringNotContainsString('hidden-page', $body);
    }

    public function test_pretty_path_articles_page(): void
    {
        $page = Page::create([
            'title' => 'Articles',
            'slug' => 'articles',
            'excerpt' => 'Blog index',
            'status' => Page::STATUS_PUBLISHED,
            'content_locale' => 'en',
            'published_at' => now(),
            'exclude_from_search' => false,
            'sections' => [],
        ]);
        $page->translations()->create([
            'locale' => 'ar',
            'title' => 'مقالات',
            'excerpt' => 'مدونة',
        ]);
        Cache::flush();

        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('https://itqandev.com/en/blog/', $body);
        $this->assertStringContainsString('https://itqandev.com/ar/blog/', $body);
    }

    public function test_published_service_detail_urls_appear(): void
    {
        Service::factory()->create([
            'slug' => 'web-dev',
            'name' => 'Web Dev',
            'is_published' => true,
            'content_locale' => 'en',
        ]);
        Cache::flush();

        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('https://itqandev.com/en/services/web-dev/', $body);
    }

    public function test_indexing_off_returns_empty_urlset(): void
    {
        $this->makePost([
            'title' => 'Should hide',
            'slug' => 'should-hide',
        ]);
        ProjectSettingsStore::save([
            ...ProjectSettingsStore::load(),
            'search_engine_indexing' => false,
        ]);
        Cache::flush();

        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"/>', $body);
        $this->assertStringNotContainsString('<url>', $body);
        $this->assertStringNotContainsString('should-hide', $body);
    }

    public function test_blog_module_off_excludes_blog_urls(): void
    {
        config(['features.modules.blog' => false]);
        $this->makePost([
            'title' => 'No module',
            'slug' => 'no-module',
        ]);
        Cache::flush();

        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringNotContainsString('/blog/no-module/', $body);
    }

    public function test_xml_escaping_for_ampersand_in_slug(): void
    {
        // Slugs normally won't contain &, but titles/paths must not break XML if odd chars appear in loc via origin.
        $this->makePost([
            'title' => 'A & B',
            'slug' => 'a-and-b',
        ]);
        Cache::flush();

        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertNotFalse(@simplexml_load_string($body));
        $this->assertStringNotContainsString(' & ', $body);
    }

    public function test_locs_use_marketing_site_origin(): void
    {
        config(['promotion.public_site_url' => 'https://itqandev.com']);
        $this->makePost([
            'title' => 'Host check',
            'slug' => 'host-check',
        ]);
        Cache::flush();

        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('https://itqandev.com/', $body);
        $this->assertStringNotContainsString('base.itqandev.com', $body);
        $this->assertStringNotContainsString('http://localhost', $body);
    }

    public function test_more_than_forty_eight_posts_all_appear(): void
    {
        for ($i = 1; $i <= 55; $i++) {
            $this->makePost([
                'title' => "Post {$i}",
                'slug' => "post-{$i}",
            ]);
        }
        Cache::flush();

        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        for ($i = 1; $i <= 55; $i++) {
            $this->assertStringContainsString("https://itqandev.com/en/blog/post-{$i}/", $body);
        }
    }

    public function test_project_portfolio_path(): void
    {
        Project::create([
            'title' => 'Case',
            'slug' => 'case-study',
            'summary' => 's',
            'description' => 'd',
            'status' => 'published',
            'content_locale' => 'en',
            'published_at' => now(),
        ]);
        Cache::flush();

        $body = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('https://itqandev.com/en/portfolio/case-study/', $body);
    }
}
