<?php

namespace Tests\Feature;

use App\Models\AppMedia as Media;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Tests\TestCase;

class MediaMaxDimensionClampTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');
        Config::set('media.queue_image_processing', false);
        Config::set('media.convert_to_webp', false);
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

    public function test_oversized_jpeg_is_clamped_to_max_dimension(): void
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagejpeg')) {
            $this->markTestSkipped('GD JPEG support is not available in this PHP build.');
        }

        Config::set('media.max_image_dimension', 200);

        $admin = User::query()->where('email', 'admin@credocode.test')->first();
        $this->assertNotNull($admin);

        $jpeg = UploadedFile::fake()->image('huge.jpg', 800, 400);

        $response = $this->withHeaders($this->bearerHeaders($admin))
            ->post('/api/v1/media/upload', [
                'file' => $jpeg,
            ]);

        $response->assertCreated();
        $id = (int) $response->json('data.id');
        $media = Media::query()->findOrFail($id);

        $manager = new ImageManager(new Driver());
        $image = $manager->read(Storage::disk($media->disk)->get($media->getPathRelativeToRoot()));

        $this->assertLessThanOrEqual(200, max($image->width(), $image->height()));
        $this->assertSame(200, (int) ($media->custom_properties['width'] ?? 0));
        $this->assertSame(100, (int) ($media->custom_properties['height'] ?? 0));
    }

    public function test_small_image_is_not_upscaled(): void
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagejpeg')) {
            $this->markTestSkipped('GD JPEG support is not available in this PHP build.');
        }

        Config::set('media.max_image_dimension', 2560);

        $admin = User::query()->where('email', 'admin@credocode.test')->first();
        $this->assertNotNull($admin);

        $jpeg = UploadedFile::fake()->image('small.jpg', 40, 30);

        $response = $this->withHeaders($this->bearerHeaders($admin))
            ->post('/api/v1/media/upload', [
                'file' => $jpeg,
            ]);

        $response->assertCreated();
        $id = (int) $response->json('data.id');
        $media = Media::query()->findOrFail($id);

        $this->assertSame(40, (int) ($media->custom_properties['width'] ?? 0));
        $this->assertSame(30, (int) ($media->custom_properties['height'] ?? 0));
    }

    public function test_clamp_disabled_when_max_dimension_is_zero(): void
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagejpeg')) {
            $this->markTestSkipped('GD JPEG support is not available in this PHP build.');
        }

        Config::set('media.max_image_dimension', 0);

        $admin = User::query()->where('email', 'admin@credocode.test')->first();
        $this->assertNotNull($admin);

        $jpeg = UploadedFile::fake()->image('wide.jpg', 500, 100);

        $response = $this->withHeaders($this->bearerHeaders($admin))
            ->post('/api/v1/media/upload', [
                'file' => $jpeg,
            ]);

        $response->assertCreated();
        $id = (int) $response->json('data.id');
        $media = Media::query()->findOrFail($id);

        $this->assertSame(500, (int) ($media->custom_properties['width'] ?? 0));
        $this->assertSame(100, (int) ($media->custom_properties['height'] ?? 0));
    }
}
