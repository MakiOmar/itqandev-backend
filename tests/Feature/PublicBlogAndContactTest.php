<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class PublicBlogAndContactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_public_blog_lists_published_posts_only(): void
    {
        $admin = User::query()->where('email', 'admin@credocode.test')->first();
        $this->assertNotNull($admin);

        BlogPost::query()->create([
            'title' => 'Published Post',
            'slug' => 'published-post',
            'excerpt' => 'Excerpt',
            'content' => '<p>Body</p>',
            'status' => 'published',
            'featured' => false,
            'author_id' => $admin->id,
            'published_at' => now(),
        ]);

        BlogPost::query()->create([
            'title' => 'Draft Post',
            'slug' => 'draft-post',
            'excerpt' => 'Excerpt',
            'content' => '<p>Body</p>',
            'status' => 'draft',
            'featured' => false,
            'author_id' => $admin->id,
        ]);

        $this->getJson('/api/public/blog-posts')
            ->assertOk();

        $this->getJson('/api/public/blog-posts/published-post')
            ->assertOk()
            ->assertJsonPath('data.slug', 'published-post')
            ->assertJsonPath('data.sections', []);

        $this->getJson('/api/public/blog-posts')
            ->assertOk()
            ->assertJsonMissingPath('data.0.sections');

        $this->getJson('/api/public/blog-posts/draft-post')
            ->assertNotFound();
    }

    public function test_public_blog_show_returns_presented_sections_not_list(): void
    {
        $admin = User::query()->where('email', 'admin@credocode.test')->first();
        $this->assertNotNull($admin);

        BlogPost::query()->create([
            'title' => 'Layout Post',
            'slug' => 'layout-post',
            'excerpt' => 'Excerpt',
            'content' => '<p>Body</p>',
            'status' => 'published',
            'featured' => false,
            'author_id' => $admin->id,
            'published_at' => now(),
            'sections' => [
                [
                    'type' => 'layout',
                    'layout_width' => 'boxed',
                    'rows' => [
                        [
                            'columns' => [
                                [
                                    'span' => ['mobile' => 12, 'tablet' => 12, 'desktop' => 12],
                                    'blocks' => [
                                        ['type' => 'cta', 'settings' => ['title' => 'Read more']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $this->getJson('/api/public/blog-posts/layout-post')
            ->assertOk()
            ->assertJsonPath('data.slug', 'layout-post')
            ->assertJsonPath('data.sections.0.type', 'layout')
            ->assertJsonStructure(['data' => ['canonical_query']]);

        $this->getJson('/api/public/blog-posts')
            ->assertOk()
            ->assertJsonMissingPath('data.0.sections');
    }

    public function test_public_blog_show_presents_article_hero_and_callout_kits(): void
    {
        $admin = User::query()->where('email', 'admin@credocode.test')->first();
        $this->assertNotNull($admin);

        BlogPost::query()->create([
            'title' => 'Agency Guide',
            'slug' => 'agency-guide',
            'excerpt' => 'How to choose',
            'content' => null,
            'status' => 'published',
            'featured' => false,
            'author_id' => $admin->id,
            'published_at' => now(),
            'sections' => [
                [
                    'type' => 'layout',
                    'layout_width' => 'full',
                    'rows' => [
                        [
                            'columns' => [
                                [
                                    'span' => ['mobile' => 12, 'tablet' => 12, 'desktop' => 12],
                                    'blocks' => [
                                        [
                                            'kind' => 'kit',
                                            'type' => 'blog_article_hero',
                                            'settings' => [
                                                'eyebrow' => 'GUIDE',
                                                'title' => 'Agency Guide',
                                                'body' => '<p>Intro</p>',
                                                'tone' => 'dark',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    'type' => 'layout',
                    'layout_width' => 'boxed',
                    'rows' => [
                        [
                            'columns' => [
                                [
                                    'span' => ['mobile' => 12, 'tablet' => 12, 'desktop' => 12],
                                    'blocks' => [
                                        [
                                            'kind' => 'kit',
                                            'type' => 'callout',
                                            'settings' => [
                                                'label' => 'THE TAKEAWAY',
                                                'body' => 'Own the outcomes.',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $this->getJson('/api/public/blog-posts/agency-guide')
            ->assertOk()
            ->assertJsonPath('data.sections.0.rows.0.columns.0.blocks.0.type', 'blog_article_hero')
            ->assertJsonPath('data.sections.1.rows.0.columns.0.blocks.0.type', 'callout')
            ->assertJsonPath('data.sections.0.rows.0.columns.0.blocks.0.settings.title', 'Agency Guide');
    }

    public function test_contact_form_accepts_submission(): void
    {
        Config::set('features.modules.forms', false);

        $this->postJson('/api/contact', [
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'subject' => 'Hello',
            'message' => 'Test message body',
        ])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_contact_fallback_rejects_filled_honeypot(): void
    {
        Config::set('features.modules.forms', false);

        $this->postJson('/api/contact', [
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'subject' => 'Hello',
            'message' => 'Test message body',
            '_gotcha' => 'https://spam.example',
        ])->assertUnprocessable();
    }

    public function test_public_site_content_returns_payload(): void
    {
        $this->getJson('/api/public/site-content')
            ->assertOk()
            ->assertJsonStructure([
                'success',
                'data' => ['pricingTiers', 'faq', 'contact', 'about', 'techStack'],
            ]);
    }
}
