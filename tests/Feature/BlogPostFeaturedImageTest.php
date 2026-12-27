<?php

namespace Tests\Feature;

use App\Models\AppMedia;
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

    public function test_featured_image_id_attaches_shows_and_removes_a_library_image(): void
    {
        $headers = $this->editorHeaders();
        $mediaId = $this->withHeaders($headers)
            ->post('/api/v1/media/upload', ['file' => UploadedFile::fake()->image('cover.jpg', 640, 360)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');
        AppMedia::query()->whereKey($mediaId)->update(['alt_text' => 'Cover alt']);

        $id = $this->withHeaders($headers)
            ->postJson('/api/v1/blog-posts', ['title' => 'Picked', 'slug' => 'picked', 'status' => 'published'])
            ->assertCreated()
            ->assertJsonPath('featured_image', null)
            ->json('id');

        $attached = $this->withHeaders($headers)
            ->putJson("/api/v1/blog-posts/{$id}", ['featured_image_id' => $mediaId])
            ->assertOk()
            ->assertJsonPath('featured_image.alt_text', 'Cover alt')
            ->assertJsonMissingPath('media')
            ->json('featured_image.id');
        $this->assertNotSame($mediaId, $attached);

        $this->withHeaders($headers)
            ->getJson("/api/v1/blog-posts/{$id}")
            ->assertOk()
            ->assertJsonPath('featured_image.id', $attached)
            ->assertJsonMissingPath('media');

        $this->withHeaders($headers)
            ->putJson("/api/v1/blog-posts/{$id}", ['title' => 'Picked again', 'featured_image_id' => $attached])
            ->assertOk()
            ->assertJsonPath('featured_image.id', $attached);

        $this->assertNotNull($this->getJson('/api/public/blog-posts/picked')->json('data.cover_image'));

        $this->withHeaders($headers)
            ->putJson("/api/v1/blog-posts/{$id}", ['featured_image_id' => null])
            ->assertOk()
            ->assertJsonPath('featured_image', null);
        $this->assertDatabaseHas('media', ['id' => $mediaId]);
    }

    public function test_media_endpoint_attaches_existing_media_once(): void
    {
        $headers = $this->editorHeaders();
        $mediaId = $this->withHeaders($headers)
            ->post('/api/v1/media/upload', ['file' => UploadedFile::fake()->image('cover.jpg', 320, 180)], ['Accept' => 'application/json'])
            ->json('data.id');
        $id = $this->withHeaders($headers)
            ->postJson('/api/v1/blog-posts', ['title' => 'Endpoint', 'status' => 'draft'])
            ->json('id');

        $attached = $this->withHeaders($headers)
            ->postJson("/api/v1/media/blog-post/{$id}/featured_image", ['media_id' => $mediaId])
            ->assertCreated()
            ->json('data.id');

        $this->withHeaders($headers)
            ->postJson("/api/v1/media/blog-post/{$id}/featured_image", ['media_id' => $attached])
            ->assertCreated()
            ->assertJsonPath('data.id', $attached);
    }

    public function test_featured_image_id_must_be_an_image(): void
    {
        $headers = $this->editorHeaders();
        $id = $this->withHeaders($headers)
            ->postJson('/api/v1/blog-posts', ['title' => 'Doc', 'status' => 'draft'])
            ->json('id');
        $doc = BlogPost::query()->findOrFail($id)
            ->addMediaFromString('notes')->usingFileName('notes.txt')->toMediaCollection('gallery');

        $this->withHeaders($headers)
            ->putJson("/api/v1/blog-posts/{$id}", ['featured_image_id' => $doc->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['featured_image_id']);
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
