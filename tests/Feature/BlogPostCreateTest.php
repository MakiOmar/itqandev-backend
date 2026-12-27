<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlogPostCreateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * @return array<string, string>
     */
    private function editorHeaders(): array
    {
        $user = User::factory()->create();
        $user->assignRole('editor');

        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    public function test_post_without_content_is_created(): void
    {
        $response = $this->withHeaders($this->editorHeaders())
            ->postJson('/api/v1/blog-posts', [
                'title' => 'Title only draft',
                'slug' => 'title-only-draft',
                'status' => 'draft',
            ])
            ->assertCreated()
            ->assertJsonPath('slug', 'title-only-draft');

        $this->assertNull(BlogPost::query()->findOrFail($response->json('id'))->content);
    }

    public function test_content_can_be_cleared_on_update(): void
    {
        $headers = $this->editorHeaders();
        $id = $this->withHeaders($headers)
            ->postJson('/api/v1/blog-posts', [
                'title' => 'With body',
                'slug' => 'with-body',
                'status' => 'draft',
                'content' => '<p>Body</p>',
            ])
            ->assertCreated()
            ->json('id');

        $this->withHeaders($headers)
            ->putJson("/api/v1/blog-posts/{$id}", ['content' => null])
            ->assertOk();

        $this->assertNull(BlogPost::query()->findOrFail($id)->content);
    }

    public function test_create_requires_title_and_auth(): void
    {
        $this->postJson('/api/v1/blog-posts', ['title' => 'x', 'status' => 'draft'])
            ->assertUnauthorized();

        $this->withHeaders($this->editorHeaders())
            ->postJson('/api/v1/blog-posts', ['status' => 'draft'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title']);
    }

    public function test_admin_form_body_stores_published_at(): void
    {
        $headers = $this->editorHeaders();
        $body = [
            'title' => 'Dated post',
            'slug' => 'dated-post',
            'excerpt' => 'Excerpt',
            'content' => '<p>Body</p>',
            'status' => 'published',
            'content_locale' => null,
            'featured' => false,
            'published_at' => '2025-03-04T09:30:00Z',
        ];

        $id = $this->withHeaders($headers)
            ->postJson('/api/v1/blog-posts', $body)
            ->assertCreated()
            ->json('id');
        $this->assertSame('2025-03-04 09:30:00', BlogPost::query()->findOrFail($id)->published_at->format('Y-m-d H:i:s'));

        $this->withHeaders($headers)
            ->putJson("/api/v1/blog-posts/{$id}", [...$body, 'published_at' => '2025-03-05T12:00:00+02:00'])
            ->assertOk();
        $this->assertSame('2025-03-05 10:00:00', BlogPost::query()->findOrFail($id)->published_at->format('Y-m-d H:i:s'));

        $this->getJson('/api/public/blog-posts/dated-post')
            ->assertOk()
            ->assertJsonPath('data.date', '2025-03-05T10:00:00+00:00');
    }

    public function test_unknown_fields_are_rejected(): void
    {
        $headers = $this->editorHeaders();
        $this->withHeaders($headers)
            ->postJson('/api/v1/blog-posts', ['title' => 'x', 'status' => 'draft', 'publishedAt' => '2025-01-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['publishedAt']);

        $id = $this->withHeaders($headers)
            ->postJson('/api/v1/blog-posts', ['title' => 'x', 'status' => 'draft'])
            ->json('id');
        $this->withHeaders($headers)
            ->putJson("/api/v1/blog-posts/{$id}", ['id' => $id, 'title' => 'y'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['id']);
    }

    public function test_publishing_without_a_date_stamps_now(): void
    {
        $headers = $this->editorHeaders();
        $this->freezeSecond();

        $created = $this->withHeaders($headers)
            ->postJson('/api/v1/blog-posts', ['title' => 'Now', 'status' => 'published', 'published_at' => null])
            ->assertCreated()
            ->json('id');
        $this->assertTrue(BlogPost::query()->findOrFail($created)->published_at->equalTo(now()));

        $draft = $this->withHeaders($headers)
            ->postJson('/api/v1/blog-posts', ['title' => 'Later', 'status' => 'draft'])
            ->assertJsonPath('published_at', null)
            ->json('id');
        $this->withHeaders($headers)->putJson("/api/v1/blog-posts/{$draft}", ['status' => 'published'])->assertOk();
        $this->assertTrue(BlogPost::query()->findOrFail($draft)->published_at->equalTo(now()));
    }

    public function test_legacy_undated_post_keeps_null_and_sorts_by_created_at(): void
    {
        $headers = $this->editorHeaders();
        $author = User::factory()->create();
        BlogPost::query()->create([
            'title' => 'Old', 'slug' => 'old', 'status' => 'published',
            'author_id' => $author->id, 'published_at' => now()->subYear(),
        ]);
        $legacy = BlogPost::query()->create([
            'title' => 'Legacy', 'slug' => 'legacy', 'status' => 'published', 'author_id' => $author->id,
        ]);

        $this->withHeaders($headers)
            ->putJson("/api/v1/blog-posts/{$legacy->id}", ['title' => 'Legacy renamed', 'status' => 'published'])
            ->assertOk()
            ->assertJsonPath('published_at', null);

        $this->getJson('/api/public/blog-posts')->assertOk()->assertJsonPath('data.0.slug', 'legacy');
    }

    public function test_create_initializes_empty_sections_and_update_normalizes_layout(): void
    {
        $headers = $this->editorHeaders();
        $id = $this->withHeaders($headers)
            ->postJson('/api/v1/blog-posts', [
                'title' => 'Builder post',
                'slug' => 'builder-post',
                'status' => 'draft',
            ])
            ->assertCreated()
            ->json('id');

        $this->assertSame([], BlogPost::query()->findOrFail($id)->sections);

        $this->withHeaders($headers)
            ->putJson("/api/v1/blog-posts/{$id}", [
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
                                            ['type' => 'cta', 'settings' => ['title' => 'Hello']],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ])
            ->assertOk();

        $sections = BlogPost::query()->findOrFail($id)->sections;
        $this->assertIsArray($sections);
        $this->assertSame('layout', $sections[0]['type'] ?? null);
        $this->assertSame('cta', $sections[0]['rows'][0]['columns'][0]['blocks'][0]['type'] ?? null);

        $this->withHeaders($headers)
            ->putJson("/api/v1/blog-posts/{$id}", ['title' => 'Builder post renamed'])
            ->assertOk();

        $this->assertNotEmpty(BlogPost::query()->findOrFail($id)->sections);
    }
}
