<?php

namespace App\Models;

use App\Casts\JsonWithAppMediaUrls;
use App\Concerns\RefreshesCache;
use App\Models\Concerns\HasPublicPublishSchedule;
use App\Support\CacheKey;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Cache;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class BlogPost extends Model implements HasMedia
{
    use HasFactory, HasPublicPublishSchedule, InteractsWithMedia, RefreshesCache;

    public const PUBLIC_CACHE_VERSION_KEY = 'blog_posts:cache_version';

    public static function publicCacheVersion(): int
    {
        return (int) Cache::get(self::PUBLIC_CACHE_VERSION_KEY, 1);
    }

    public static function bumpPublicCacheVersion(): void
    {
        CacheKey::incrementVersion(self::PUBLIC_CACHE_VERSION_KEY);
        CacheKey::bump(self::class);
    }

    protected static function booted(): void
    {
        static::saving(function (BlogPost $post) {
            $slug = strtolower((string) $post->slug);
            if ($slug !== '') {
                BlogPostTombstone::query()->where('slug', $slug)->delete();
            }
        });

        static::deleting(function (BlogPost $post) {
            $slug = strtolower((string) $post->slug);
            if ($slug === '') {
                return;
            }
            BlogPostTombstone::query()->updateOrCreate(['slug' => $slug]);
        });
    }

    protected $fillable = [
        'title',
        'slug',
        'content_locale',
        'excerpt',
        'content',
        'sections',
        'status',
        'featured',
        'author_id',
        'published_at',
        'header_layout_id',
        'footer_layout_id',
    ];

    protected $casts = [
        'featured' => 'boolean',
        'published_at' => 'datetime',
        'sections' => JsonWithAppMediaUrls::class,
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function seoMetas(): MorphMany
    {
        return $this->morphMany(SeoMeta::class, 'seoable');
    }

    public function translations()
    {
        return $this->hasMany(BlogPostTranslation::class);
    }

    public function headerLayout()
    {
        return $this->belongsTo(ChromeLayout::class, 'header_layout_id');
    }

    public function footerLayout()
    {
        return $this->belongsTo(ChromeLayout::class, 'footer_layout_id');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('featured_image')->singleFile();
        $this->addMediaCollection('gallery')->useDisk('public');
    }
}
