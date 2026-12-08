<?php

namespace App\Http\Resources;

use App\Support\MediaPresentation;
use App\Support\SeoMetaPresenter;
use App\Support\SiteLanguages;
use App\Support\TranslatableContentPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public blog post payload for marketing site.
 */
class PublicBlogPostResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $featured = MediaPresentation::first($this->resource, 'featured_image');
        $coverUrl = MediaPresentation::cardUrl($featured);
        $ogUrl = MediaPresentation::ogUrl($featured);
        $objectPosition = MediaPresentation::objectPositionCss($featured);

        $present = TranslatableContentPresenter::requestedPresentationLocale($request);
        $primaryLocale = SiteLanguages::primaryLocaleForContent($this->content_locale);

        $seoMeta = null;
        if ($this->relationLoaded('seoMetas')) {
            $picked = SeoMetaPresenter::pickLocalized($this->seoMetas, $present, $primaryLocale);
            $seoMeta = SeoMetaPresenter::toPublicSnippet($picked);
        }

        $authorName = $this->relationLoaded('author') && $this->author
            ? $this->author->publicAuthorName()
            : null;

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'excerpt' => $this->excerpt,
            'body' => $this->content,
            'content' => $this->content,
            'date' => $this->published_at?->toIso8601String() ?? $this->created_at?->toIso8601String(),
            'published_at' => $this->published_at?->toIso8601String(),
            'author' => $authorName,
            'coverImage' => $coverUrl,
            'cover_image' => $coverUrl,
            'ogImage' => $ogUrl,
            'og_image' => $ogUrl,
            'object_position' => $objectPosition,
            'seo_meta' => $seoMeta,
            'seoMeta' => $seoMeta,
        ];
    }
}
