<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PromotionApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['features.modules.promotion' => true, 'features.modules.seo' => true]);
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
}
