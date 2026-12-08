<?php

namespace App\Services;

use App\Models\AppMedia as Media;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Interfaces\ImageInterface;

class MediaFramingService
{
    public const DERIVATIVE_OG = 'og';

    public const DERIVATIVE_CARD = 'card';

    /** @var array<string, array{width: int, height: int}> */
    public const DERIVATIVE_SIZES = [
        self::DERIVATIVE_OG => ['width' => 1200, 'height' => 630],
        self::DERIVATIVE_CARD => ['width' => 600, 'height' => 600],
    ];

    protected ImageManager $imageManager;

    public function __construct()
    {
        $this->imageManager = new ImageManager(new Driver());
    }

    /**
     * Validate, store focal/crop on custom_properties, regenerate derived files.
     * Never overwrites the master file.
     *
     * @param  array{focal?: array{x?: mixed, y?: mixed}, crop?: array{x?: mixed, y?: mixed, width?: mixed, height?: mixed}|null}  $input
     */
    public function updateFraming(Media $media, array $input): Media
    {
        if (! str_starts_with(strtolower((string) $media->mime_type), 'image/')
            || in_array(strtolower((string) $media->mime_type), ['image/svg+xml', 'image/gif'], true)) {
            throw ValidationException::withMessages([
                'media' => 'Framing is only available for raster images.',
            ]);
        }

        $props = is_array($media->custom_properties) ? $media->custom_properties : [];

        if (array_key_exists('focal', $input)) {
            $props['focal'] = $this->normalizeFocal($input['focal'] ?? null);
        } elseif (! isset($props['focal'])) {
            $props['focal'] = ['x' => 50.0, 'y' => 50.0];
        }

        if (array_key_exists('crop', $input)) {
            $props['crop'] = $this->normalizeCrop($input['crop'] ?? null);
        }

        $media->custom_properties = $props;
        $media->save();

        $this->regenerateDerivatives($media);

        return $media->fresh() ?? $media;
    }

    public function regenerateDerivatives(Media $media): void
    {
        if (! $media->disk) {
            return;
        }

        $disk = Storage::disk($media->disk);
        $sourcePath = $media->getPathRelativeToRoot();
        if (! $disk->exists($sourcePath)) {
            return;
        }

        try {
            $master = $this->imageManager->read($disk->get($sourcePath));
            $props = is_array($media->custom_properties) ? $media->custom_properties : [];
            $focal = $this->normalizeFocal($props['focal'] ?? ['x' => 50, 'y' => 50]);
            $crop = isset($props['crop']) ? $this->normalizeCrop($props['crop']) : null;

            $quality = max(1, min(100, (int) config('media.webp_quality', 85)));
            $derivativePaths = [];

            foreach (self::DERIVATIVE_SIZES as $name => $size) {
                $frame = clone $master;
                $frame = $this->applyFraming($frame, $size['width'], $size['height'], $focal, $crop);
                $path = $this->derivativePath($media, $name);
                $disk->put($path, (string) $frame->encode(new WebpEncoder(quality: $quality, strip: true)));
                $derivativePaths[$name] = $path;
            }

            $props['derivatives'] = $derivativePaths;
            $media->custom_properties = $props;
            $media->save();
        } catch (\Throwable $e) {
            Log::warning('Media framing derivatives failed', [
                'media_id' => $media->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Absolute public URL for a derivative, or null when missing.
     */
    public function derivativeUrl(Media $media, string $name): ?string
    {
        $props = is_array($media->custom_properties) ? $media->custom_properties : [];
        $path = $props['derivatives'][$name] ?? null;
        if (! is_string($path) || $path === '' || ! $media->disk) {
            // Fall back to conventional path when props lack an entry.
            $path = $this->derivativePath($media, $name);
        }

        $disk = Storage::disk($media->disk);
        if (! $disk->exists($path)) {
            return null;
        }

        $url = $disk->url($path);

        return filter_var($url, FILTER_VALIDATE_URL) ? $url : url($url);
    }

    /**
     * @return array{x: float, y: float}
     */
    public function framingFocal(Media $media): array
    {
        $props = is_array($media->custom_properties) ? $media->custom_properties : [];

        return $this->normalizeFocal($props['focal'] ?? ['x' => 50, 'y' => 50]);
    }

    /**
     * @return array{x: float, y: float, width: float, height: float}|null
     */
    public function framingCrop(Media $media): ?array
    {
        $props = is_array($media->custom_properties) ? $media->custom_properties : [];
        if (! isset($props['crop'])) {
            return null;
        }

        try {
            return $this->normalizeCrop($props['crop']);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * CSS object-position from focal percentages.
     */
    public function objectPositionCss(Media $media): string
    {
        $focal = $this->framingFocal($media);

        return round($focal['x'], 2).'% '.round($focal['y'], 2).'%';
    }

    public function deleteDerivatives(Media $media): void
    {
        if (! $media->disk) {
            return;
        }

        $disk = Storage::disk($media->disk);
        $props = is_array($media->custom_properties) ? $media->custom_properties : [];
        $paths = [];

        if (isset($props['derivatives']) && is_array($props['derivatives'])) {
            foreach ($props['derivatives'] as $path) {
                if (is_string($path) && $path !== '') {
                    $paths[] = $path;
                }
            }
        }

        foreach (array_keys(self::DERIVATIVE_SIZES) as $name) {
            $paths[] = $this->derivativePath($media, $name);
        }

        foreach (array_unique($paths) as $path) {
            try {
                if ($disk->exists($path)) {
                    $disk->delete($path);
                }
            } catch (\Throwable) {
                // ignore missing derivatives
            }
        }
    }

    public function derivativePath(Media $media, string $name): string
    {
        $path = dirname($media->getPathRelativeToRoot());
        $filename = pathinfo($media->file_name, PATHINFO_FILENAME);

        return $path.'/'.$filename.'-'.$name.'.webp';
    }

    /**
     * @param  array{x: float, y: float}  $focal
     * @param  array{x: float, y: float, width: float, height: float}|null  $crop
     */
    protected function applyFraming(
        ImageInterface $image,
        int $targetW,
        int $targetH,
        array $focal,
        ?array $crop,
    ): ImageInterface {
        if ($crop !== null) {
            $sw = $image->width();
            $sh = $image->height();
            $x = (int) round($sw * $crop['x'] / 100);
            $y = (int) round($sh * $crop['y'] / 100);
            $w = max(1, (int) round($sw * $crop['width'] / 100));
            $h = max(1, (int) round($sh * $crop['height'] / 100));
            $w = min($w, $sw - $x);
            $h = min($h, $sh - $y);
            $image = $image->crop($w, $h, $x, $y);
        }

        return $this->coverFromFocal($image, $targetW, $targetH, $focal['x'], $focal['y']);
    }

    protected function coverFromFocal(
        ImageInterface $image,
        int $targetW,
        int $targetH,
        float $fx,
        float $fy,
    ): ImageInterface {
        $sw = $image->width();
        $sh = $image->height();
        if ($sw < 1 || $sh < 1) {
            return $image->cover($targetW, $targetH);
        }

        $targetRatio = $targetW / $targetH;
        $srcRatio = $sw / $sh;

        if ($srcRatio > $targetRatio) {
            $cropH = $sh;
            $cropW = max(1, (int) round($sh * $targetRatio));
        } else {
            $cropW = $sw;
            $cropH = max(1, (int) round($sw / $targetRatio));
        }

        $maxX = max(0, $sw - $cropW);
        $maxY = max(0, $sh - $cropH);
        $x = (int) round(($fx / 100) * $sw - $cropW / 2);
        $y = (int) round(($fy / 100) * $sh - $cropH / 2);
        $x = max(0, min($maxX, $x));
        $y = max(0, min($maxY, $y));

        return $image->crop($cropW, $cropH, $x, $y)->scale($targetW, $targetH);
    }

    /**
     * @return array{x: float, y: float}
     */
    protected function normalizeFocal(mixed $focal): array
    {
        if (! is_array($focal)) {
            throw ValidationException::withMessages(['focal' => 'Focal must be an object with x and y.']);
        }

        $x = $this->percent($focal['x'] ?? null, 'focal.x');
        $y = $this->percent($focal['y'] ?? null, 'focal.y');

        return ['x' => $x, 'y' => $y];
    }

    /**
     * @return array{x: float, y: float, width: float, height: float}|null
     */
    protected function normalizeCrop(mixed $crop): ?array
    {
        if ($crop === null) {
            return null;
        }
        if (! is_array($crop)) {
            throw ValidationException::withMessages(['crop' => 'Crop must be an object or null.']);
        }

        $x = $this->percent($crop['x'] ?? null, 'crop.x');
        $y = $this->percent($crop['y'] ?? null, 'crop.y');
        $width = $this->percent($crop['width'] ?? null, 'crop.width', minExclusive: true);
        $height = $this->percent($crop['height'] ?? null, 'crop.height', minExclusive: true);

        if ($x + $width > 100.0001 || $y + $height > 100.0001) {
            throw ValidationException::withMessages([
                'crop' => 'Crop box must stay within the image (0–100%).',
            ]);
        }

        return [
            'x' => $x,
            'y' => $y,
            'width' => $width,
            'height' => $height,
        ];
    }

    protected function percent(mixed $value, string $field, bool $minExclusive = false): float
    {
        if (! is_numeric($value)) {
            throw ValidationException::withMessages([$field => 'Must be a number between 0 and 100.']);
        }
        $n = (float) $value;
        $min = $minExclusive ? 0.0001 : 0.0;
        if ($n < $min || $n > 100) {
            throw ValidationException::withMessages([$field => 'Must be a number between 0 and 100.']);
        }

        return round($n, 4);
    }
}
