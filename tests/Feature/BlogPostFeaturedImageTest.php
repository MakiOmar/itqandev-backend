<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BlogPostFeaturedImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');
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

    public function test_attach_featured_image_to_blog_post(): void
    {
        $headers = $this->editorHeaders();
        $id = $this->withHeaders($headers)
            ->postJson('/api/v1/blog-posts', [
                'title' => 'Cover draft',
                'slug' => 'cover-draft',
                'status' => 'draft',
                'excerpt' => 'Has a cover',
            ])
            ->assertCreated()
            ->json('id');

        $file = UploadedFile::fake()->image('cover.jpg', 640, 360);

        $this->withHeaders($headers)
            ->post("/api/v1/media/blog-post/{$id}/featured_image", [
                'file' => $file,
            ], [
                'Accept' => 'application/json',
            ])
            ->assertCreated()
            ->assertJsonStructure(['data' => ['id', 'url']]);

        $post = BlogPost::query()->findOrFail($id);
        $this->assertNotNull($post->getFirstMedia('featured_image'));
    }

    public function test_upload_media_then_lookup(): void
    {
        $headers = $this->editorHeaders();
        $file = UploadedFile::fake()->image('library.webp', 320, 180);

        $id = $this->withHeaders($headers)
            ->post('/api/v1/media/upload', [
                'file' => $file,
            ], [
                'Accept' => 'application/json',
            ])
            ->assertCreated()
            ->json('data.id');

        $this->assertIsInt($id);

        $this->withHeaders($headers)
            ->getJson('/api/v1/media/lookup?ids='.$id)
            ->assertOk()
            ->assertJsonFragment(['id' => $id]);
    }
}
