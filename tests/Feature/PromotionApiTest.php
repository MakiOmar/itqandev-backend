<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\User;
use App\Support\ProjectSettingsStore;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PromotionApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['features.modules.promotion' => true, 'features.modules.seo' => true]);
        ProjectSettingsStore::save([
            'default_locale' => 'en',
            'site_languages' => [
                ['code' => 'en', 'label' => 'English', 'native_label' => 'English', 'rtl' => false],
                ['code' => 'ar', 'label' => 'Arabic', 'native_label' => 'العربية', 'rtl' => true],
            ],
        ]);
        Cache::forget('project-settings');
    }

    public function test_promotion_routes_require_module(): void
    {
        config(['features.modules.promotion' => false]);
        $user = User::factory()->create();
        $user->assignRole('editor');
        $token = $user->createToken('test', ['promotion:read'])->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/promotion/audit')
            ->assertForbidden();
    }

    public function test_audit_and_empty_seo_apply(): void
    {
        $user = User::factory()->create();
        $user->assignRole('editor');
        $token = $user->createToken('agent', ['promotion:read', 'promotion:apply'])->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$token];

        $post = BlogPost::query()->create([
            'status' => 'draft',
            'title' => 'Promo Draft',
            'slug' => 'promo-draft',
            'excerpt' => 'Excerpt',
            'content' => '<p>Body</p>',
            'featured' => false,
            'author_id' => $user->id,
        ]);

        $this->withHeaders($headers)
            ->getJson('/api/v1/promotion/audit')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->withHeaders($headers)
            ->postJson('/api/v1/promotion/seo/apply', [
                'type' => 'blog-post',
                'id' => $post->id,
                'locale' => 'en',
                'fields' => [
                    'meta_title' => 'Promo Title',
                    'meta_description' => 'Promo description for search.',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'applied');

        $this->withHeaders($headers)
            ->postJson('/api/v1/promotion/seo/apply', [
                'type' => 'blog-post',
                'id' => $post->id,
                'locale' => 'en',
                'fields' => [
                    'meta_title' => 'Overwrite Attempt',
                ],
            ])
            ->assertStatus(409)
            ->assertJsonPath('data.status', 'approval_required');
    }

    public function test_token_cannot_approve_own_proposal(): void
    {
        $user = User::factory()->create();
        $user->assignRole('admin');
        $token = $user->createToken('agent', [
            'promotion:read',
            'promotion:apply',
            'promotion:publish',
        ])->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$token];

        $post = BlogPost::query()->create([
            'status' => 'draft',
            'title' => 'Own Proposal',
            'slug' => 'own-proposal',
            'excerpt' => 'Excerpt',
            'content' => '<p>Body</p>',
            'featured' => false,
            'author_id' => $user->id,
        ]);

        $create = $this->withHeaders($headers)
            ->postJson('/api/v1/promotion/proposals', [
                'target_type' => 'blog-post',
                'target_id' => $post->id,
                'action' => 'publish',
                'payload' => [],
            ])
            ->assertCreated();

        $id = $create->json('data.id');

        $this->withHeaders($headers)
            ->postJson("/api/v1/promotion/proposals/{$id}/approve", [
                'decision' => 'approve',
            ])
            ->assertForbidden();
    }

    public function test_draft_upsert_stores_secondary_translations(): void
    {
        $user = User::factory()->create();
        $user->assignRole('editor');
        $token = $user->createToken('agent', ['promotion:read', 'promotion:apply'])->plainTextToken;

        $create = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/promotion/drafts', [
                'type' => 'blog-post',
                'title' => 'English Draft',
                'excerpt' => 'EN excerpt',
                'content' => '<p>EN body</p>',
                'content_locale' => 'en',
                'translations' => [
                    [
                        'locale' => 'ar',
                        'title' => 'مسودة عربية',
                        'excerpt' => 'مقتطف',
                        'content' => '<p>محتوى</p>',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'saved')
            ->assertJsonPath('data.content_locale', 'en');

        $id = (int) $create->json('data.id');
        $post = BlogPost::query()->with('translations')->findOrFail($id);
        $this->assertSame('en', $post->content_locale);
        $this->assertSame('English Draft', $post->title);
        $this->assertCount(1, $post->translations);
        $this->assertSame('ar', $post->translations->first()->locale);
        $this->assertSame('مسودة عربية', $post->translations->first()->title);
    }

    public function test_seo_apply_accepts_locales_batch(): void
    {
        $user = User::factory()->create();
        $user->assignRole('editor');
        $token = $user->createToken('agent', ['promotion:read', 'promotion:apply'])->plainTextToken;

        $post = BlogPost::query()->create([
            'status' => 'draft',
            'title' => 'Batch SEO',
            'slug' => 'batch-seo',
            'excerpt' => 'Excerpt',
            'content' => '<p>Body</p>',
            'featured' => false,
            'author_id' => $user->id,
            'content_locale' => 'en',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/promotion/seo/apply', [
                'type' => 'blog-post',
                'id' => $post->id,
                'locales' => [
                    'en' => [
                        'meta_title' => 'EN Title',
                        'meta_description' => 'EN description for search engines.',
                    ],
                    'ar' => [
                        'meta_title' => 'عنوان عربي',
                        'meta_description' => 'وصف عربي لمحركات البحث.',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'applied')
            ->assertJsonCount(2, 'data.results');

        $this->assertDatabaseHas('seo_metas', [
            'seoable_type' => BlogPost::class,
            'seoable_id' => $post->id,
            'locale' => 'en',
            'meta_title' => 'EN Title',
        ]);
        $this->assertDatabaseHas('seo_metas', [
            'seoable_type' => BlogPost::class,
            'seoable_id' => $post->id,
            'locale' => 'ar',
            'meta_title' => 'عنوان عربي',
        ]);
    }
}
