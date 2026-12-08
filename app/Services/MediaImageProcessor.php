<?php

namespace App\Services;

use App\Models\AppMedia as Media;
use App\Support\MediaSettings;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Interfaces\ImageInterface;

class MediaImageProcessor
{
    /** @var list<string> */
    private const CONVERTIBLE_MIME_TYPES = [
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/avif',
        'image/bmp',
        'image/x-ms-bmp',
    ];

    /** @var list<string> */
    private const CLAMPABLE_MIME_TYPES = [
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/avif',
        'image/bmp',
        'image/x-ms-bmp',
        'image/webp',
    ];

    protected ImageManager $imageManager;

    public function __construct()
    {
        $this->imageManager = new ImageManager(new Driver());
    }

    /**
     * Clamp oversized rasters, convert to WebP (when enabled), strip EXIF/metadata,
     * and record post-process width/height on custom_properties.
     */
    public function processAfterUpload(Media $media): Media
    {
        $media = $this->clampMaxDimension($media);

        if (MediaSettings::convertToWebpEnabled() && $this->shouldConvertToWebp($media)) {
            $media = $this->convertMediaFileToWebp($media);
        }

        return $this->recordDimensions($media);
    }

    /**
     * Scale so the longest edge is at most MEDIA_MAX_IMAGE_DIMENSION (0 = off).
     * SVG and GIF are left unchanged.
     */
    public function clampMaxDimension(Media $media): Media
    {
        $max = (int) config('media.max_image_dimension', 2560);
        if ($max <= 0) {
            return $media;
        }

        if (! $this->shouldClamp($media)) {
            return $media;
        }

        if (! $media->disk) {
            return $media;
        }

        $disk = Storage::disk($media->disk);
        $path = $media->getPathRelativeToRoot();

        if (! $disk->exists($path)) {
            return $media;
        }

        try {
            $image = $this->imageManager->read($disk->get($path));
            $width = $image->width();
            $height = $image->height();

            if ($width <= $max && $height <= $max) {
                return $media;
            }

            $image->scaleDown($max, $max);
            $encoded = $this->encodeForMime($image, (string) $media->mime_type);
            $disk->put($path, $encoded);

            $media->size = strlen($encoded);
            $media->save();

            return $media->fresh() ?? $media;
        } catch (\Throwable $e) {
            Log::warning('Media max-dimension clamp failed', [
                'media_id' => $media->id,
                'message' => $e->getMessage(),
            ]);

            return $media;
        }
    }

    /**
     * Persist width/height after processing (for admin UI and future srcset).
     */
    public function recordDimensions(Media $media): Media
    {
        if (! $this->isRasterForMeta($media) || ! $media->disk) {
            return $media;
        }

        $disk = Storage::disk($media->disk);
        $path = $media->getPathRelativeToRoot();
        if (! $disk->exists($path)) {
            return $media;
        }

        try {
            $image = $this->imageManager->read($disk->get($path));
            $props = $media->custom_properties ?? [];
            if (! is_array($props)) {
                $props = [];
            }
            $props['width'] = $image->width();
            $props['height'] = $image->height();
            $media->custom_properties = $props;
            $media->save();

            return $media->fresh() ?? $media;
        } catch (\Throwable $e) {
            Log::warning('Media dimension record failed', [
                'media_id' => $media->id,
                'message' => $e->getMessage(),
            ]);

            return $media;
        }
    }

    protected function shouldClamp(Media $media): bool
    {
        $mime = strtolower((string) $media->mime_type);

        return in_array($mime, self::CLAMPABLE_MIME_TYPES, true);
    }

    protected function isRasterForMeta(Media $media): bool
    {
        $mime = strtolower((string) $media->mime_type);
        if ($mime === '' || ! str_starts_with($mime, 'image/')) {
            return false;
        }

        return ! in_array($mime, ['image/svg+xml', 'image/gif'], true);
    }

    protected function shouldConvertToWebp(Media $media): bool
    {
        $mime = strtolower((string) $media->mime_type);

        if ($mime === '' || ! str_starts_with($mime, 'image/')) {
            return false;
        }

        if (in_array($mime, ['image/webp', 'image/svg+xml', 'image/gif'], true)) {
            return false;
        }

        return in_array($mime, self::CONVERTIBLE_MIME_TYPES, true);
    }

    protected function convertMediaFileToWebp(Media $media): Media
    {
        if (! $media->disk) {
            return $media;
        }

        $disk = Storage::disk($media->disk);
        $sourcePath = $media->getPathRelativeToRoot();

        if (! $disk->exists($sourcePath)) {
            return $media;
        }

        try {
            $image = $this->imageManager->read($disk->get($sourcePath));
            $quality = max(1, min(100, (int) config('media.webp_quality', 85)));
            $encoded = $image->encode(new WebpEncoder(quality: $quality, strip: true));

            $newFileName = pathinfo($media->file_name, PATHINFO_FILENAME).'.webp';
            $targetPath = dirname($sourcePath).'/'.$newFileName;

            $disk->put($targetPath, (string) $encoded);

            if ($targetPath !== $sourcePath) {
                $disk->delete($sourcePath);
            }

            $media->file_name = $newFileName;
            $media->mime_type = 'image/webp';
            $media->size = strlen((string) $encoded);
            $media->save();

            return $media->fresh() ?? $media;
        } catch (\Throwable $e) {
            Log::warning('Media WebP conversion failed', [
                'media_id' => $media->id,
                'message' => $e->getMessage(),
            ]);

            return $media;
        }
    }

    protected function encodeForMime(ImageInterface $image, string $mime): string
    {
        $mime = strtolower($mime);
        $quality = max(1, min(100, (int) config('media.webp_quality', 85)));

        if ($mime === 'image/webp') {
            return (string) $image->encode(new WebpEncoder(quality: $quality, strip: true));
        }

        return (string) $image->encode();
    }
}
