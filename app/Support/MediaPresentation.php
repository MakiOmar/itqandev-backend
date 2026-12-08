<?php

namespace App\Support;

use App\Models\AppMedia as Media;
use App\Services\MediaFramingService;
use Spatie\MediaLibrary\HasMedia;

/**
 * Public URLs and CSS object-position from media framing (non-destructive crop/focal).
 */
final class MediaPresentation
{
    public static function absoluteUrl(?Media $media): ?string
    {
        if (! $media) {
            return null;
        }
        $url = $media->getUrl();
        if ($url === '') {
            return null;
        }

        return filter_var($url, FILTER_VALIDATE_URL) ? $url : url($url);
    }

    /** Open Graph / social: derived 1200×630 when present, else master. */
    public static function ogUrl(?Media $media): ?string
    {
        if (! $media) {
            return null;
        }
        $derived = app(MediaFramingService::class)->derivativeUrl($media, MediaFramingService::DERIVATIVE_OG);

        return $derived ?: self::absoluteUrl($media);
    }

    /** Cards / listings: square card derivative when present, else master. */
    public static function cardUrl(?Media $media): ?string
    {
        if (! $media) {
            return null;
        }
        $derived = app(MediaFramingService::class)->derivativeUrl($media, MediaFramingService::DERIVATIVE_CARD);

        return $derived ?: self::absoluteUrl($media);
    }

    public static function objectPositionCss(?Media $media): ?string
    {
        if (! $media) {
            return null;
        }

        return app(MediaFramingService::class)->objectPositionCss($media);
    }

    /**
     * First media in a collection on a HasMedia model.
     */
    public static function first(HasMedia $record, string $collection): ?Media
    {
        $media = $record->getFirstMedia($collection);

        return $media instanceof Media ? $media : null;
    }
}
