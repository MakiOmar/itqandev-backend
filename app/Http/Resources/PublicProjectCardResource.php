<?php

namespace App\Http\Resources;

use App\Support\MediaPresentation;
use App\Support\SeoMetaPresenter;
use App\Support\SiteLanguages;
use App\Support\TranslatableContentPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Minimal project payload for public marketing (list / cards).
 */
class PublicProjectCardResource extends JsonResource
{
    protected static function decodeRichTextHtml(?string $html): ?string
    {
        if ($html === null || $html === '') {
            return $html;
        }

        return html_entity_decode($html, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $hero = MediaPresentation::first($this->resource, 'hero');
        $url = MediaPresentation::cardUrl($hero);
        $objectPosition = MediaPresentation::objectPositionCss($hero);

        $tags = [];
        $categories = [];
        if ($this->relationLoaded('categories')) {
            foreach ($this->categories as $c) {
                $tags[] = $c->name;
                $categories[] = [
                    'id' => $c->id,
                    'name' => $c->name,
                    'slug' => $c->slug,
                ];
            }
        }
        if ($this->relationLoaded('skills')) {
            foreach ($this->skills as $s) {
                $tags[] = $s->name;
            }
        }

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'status' => $this->status,
            'title' => $this->title,
            'summary' => $this->summary,
            'description' => self::decodeRichTextHtml($this->description),
            'featured' => (bool) $this->featured,
            'published_at' => $this->published_at?->toIso8601String(),
            'image' => $url,
            'image_alt' => $hero ? ($hero->name ?: $this->title) : null,
            'object_position' => $objectPosition,
            'tags' => array_values(array_unique(array_filter($tags))),
            'categories' => $categories,
            'seo_meta' => $this->whenLoaded('seoMetas', function () use ($request) {
                $present = TranslatableContentPresenter::requestedPresentationLocale($request);
                $primary = SiteLanguages::primaryLocaleForContent($this->resource->content_locale);
                $picked = SeoMetaPresenter::pickLocalized($this->seoMetas, $present, $primary);

                return SeoMetaPresenter::toPublicSnippet($picked);
            }),
        ];
    }
}
