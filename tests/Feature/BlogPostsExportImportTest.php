<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\User;
use App\Support\ContentExportEnvelope;
use App\Support\ProjectSettingsStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BlogPostsExportImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ProjectSettingsStore::save([
            'default_locale' => 'en',
            'site_languages' => [
                ['code' => 'en', 'label' => 'English', 'native_label' => 'English', 'rtl' => false],
                ['code' => 'ar', 'label' => 'Arabic', 'native_label' => 'العربية', 'rtl' => true],
            ],
        ]);
    }

    private function actingEditor(): User
    {
        Permission::findOrCreate('manage blog');
        $role = Role::findOrCreate('editor');
        $role->givePermissionTo('manage blog');
        $user = User::factory()->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * @return array<string, string>
     */
    private function localeHeaders(string $locale = 'en'): array
    {
        return [
            'X-Content-Locale' => $locale,
            'Accept' => 'application/json',
        ];
    }

    public function test_export_includes_builder_sections(): void
    {
        $this->actingEditor();

        $post = BlogPost::create([
            'title' => 'Export me',
            'slug' => 'export-me',
            'excerpt' => 'Excerpt',
            'content' => '<p>Body</p>',
            'status' => 'published',
            'featured' => true,
            'published_at' => now(),
            'content_locale' => 'en',
            'author_id' => User::factory()->create()->id,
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
                                        ['type' => 'cta', 'settings' => ['title' => 'Read policy']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $response = $this->withHeaders($this->localeHeaders('en'))
            ->get('/api/v1/blog-posts/export?ids[]='.$post->id);

        $response->assertOk();
        $payload = json_decode($response->streamedContent(), true);
        $this->assertSame(ContentExportEnvelope::FORMAT, $payload['format']);
        $this->assertSame(ContentExportEnvelope::ENTITY_BLOG_POSTS, $payload['entity']);
        $this->assertCount(1, $payload['items']);
        $item = $payload['items'][0];
        $this->assertSame($post->id, $item['id']);
        $this->assertSame('export-me', $item['slug']);
        $this->assertTrue($item['featured']);
        $this->assertSame('layout', $item['sections'][0]['type']);
        $this->assertSame('cta', $item['sections'][0]['rows'][0]['columns'][0]['blocks'][0]['type']);
    }

    public function test_import_upsert_creates_post_with_sections(): void
    {
        $this->actingEditor();

        $envelope = ContentExportEnvelope::build(ContentExportEnvelope::ENTITY_BLOG_POSTS, 'en', [
            [
                'slug' => 'imported-post',
                'title' => 'Imported Post',
                'excerpt' => 'Excerpt',
                'content' => '<p>Body</p>',
                'featured' => false,
                'sections' => [
                    [
                        'type' => 'cta',
                        'enabled' => true,
                        'settings' => ['title' => 'Agree'],
                    ],
                ],
            ],
        ]);

        $this->withHeaders($this->localeHeaders('en'))
            ->postJson('/api/v1/blog-posts/import', $envelope)
            ->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('entity', 'blog_posts');

        $post = BlogPost::query()->where('slug', 'imported-post')->first();
        $this->assertNotNull($post);
        $this->assertSame('Imported Post', $post->title);
        $this->assertSame('layout', $post->sections[0]['type'] ?? null);
        $this->assertSame('cta', $post->sections[0]['rows'][0]['columns'][0]['blocks'][0]['type'] ?? null);
    }

    public function test_import_translation_only_updates_title_without_wiping_sections(): void
    {
        $this->actingEditor();

        $post = BlogPost::create([
            'title' => 'Post EN',
            'slug' => 'post-export',
            'excerpt' => 'Excerpt',
            'content' => '<p>Body</p>',
            'status' => 'published',
            'featured' => false,
            'published_at' => now(),
            'content_locale' => 'en',
            'author_id' => User::factory()->create()->id,
            'sections' => [
                [
                    'type' => 'layout',
                    'rows' => [
                        [
                            'columns' => [
                                [
                                    'span' => ['mobile' => 12, 'tablet' => 12, 'desktop' => 12],
                                    'blocks' => [
                                        ['type' => 'cta', 'settings' => ['title' => 'Keep me']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $envelope = ContentExportEnvelope::build(ContentExportEnvelope::ENTITY_BLOG_POSTS, 'ar', [
            [
                'id' => $post->id,
                'slug' => 'post-export',
                'title' => 'مقال',
                'excerpt' => 'وصف',
                'content' => '<p>محتوى</p>',
                'sections' => [
                    ['type' => 'cta', 'settings' => ['title' => 'Should not replace in translation_only']],
                ],
            ],
        ]);

        $this->withHeaders($this->localeHeaders('ar'))
            ->postJson('/api/v1/blog-posts/import?mode=translation_only', $envelope)
            ->assertOk()
            ->assertJsonPath('updated', 1);

        $post->refresh();
        $this->assertSame('Post EN', $post->title);
        $this->assertSame('Keep me', $post->sections[0]['rows'][0]['columns'][0]['blocks'][0]['settings']['title'] ?? null);
        $this->assertSame('مقال', $post->translations()->where('locale', 'ar')->value('title'));
    }
}
