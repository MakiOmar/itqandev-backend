<?php

namespace Tests\Feature;

use App\Models\AppMedia as Media;
use App\Models\User;
use App\Services\MediaFramingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MediaFramingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');
        Config::set('media.queue_image_processing', false);
        Config::set('media.convert_to_webp', false);
        Config::set('media.max_image_dimension', 0);
        \App\Support\ProjectSettingsStore::save([
            'media_convert_to_webp' => false,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function bearerHeaders(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    public function test_framing_saves_focal_and_creates_derivatives_without_replacing_master(): void
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagejpeg') || ! function_exists('imagewebp')) {
            $this->markTestSkipped('GD JPEG/WebP support is not available in this PHP build.');
        }

        $admin = User::query()->where('email', 'admin@credocode.test')->first();
        $this->assertNotNull($admin);

        $upload = $this->withHeaders($this->bearerHeaders($admin))
            ->post('/api/v1/media/upload', [
                'file' => UploadedFile::fake()->image('scene.jpg', 400, 300),
            ]);
        $upload->assertCreated();
        $id = (int) $upload->json('data.id');
        $media = Media::query()->findOrFail($id);
        $masterPath = $media->getPathRelativeToRoot();
        $masterBefore = Storage::disk($media->disk)->get($masterPath);

        $response = $this->withHeaders($this->bearerHeaders($admin))
            ->putJson("/api/v1/media/{$id}/framing", [
                'focal' => ['x' => 20, 'y' => 80],
                'crop' => ['x' => 10, 'y' => 10, 'width' => 50, 'height' => 50],
            ]);

        $response->assertOk();
        $response->assertJsonPath('data.focal.x', 20);
        $response->assertJsonPath('data.focal.y', 80);
        $response->assertJsonPath('data.crop.width', 50);
        $this->assertNotNull($response->json('data.derivatives.og'));
        $this->assertNotNull($response->json('data.derivatives.card'));

        $media->refresh();
        $this->assertSame($masterBefore, Storage::disk($media->disk)->get($masterPath));

        $framing = app(MediaFramingService::class);
        $this->assertTrue(Storage::disk($media->disk)->exists($framing->derivativePath($media, 'og')));
        $this->assertTrue(Storage::disk($media->disk)->exists($framing->derivativePath($media, 'card')));
    }
}
