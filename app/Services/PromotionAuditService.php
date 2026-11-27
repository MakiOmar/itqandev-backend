<?php

namespace App\Services;

use App\Models\BlogPost;
use App\Models\Project;
use App\Models\Service;
use App\Support\FeatureModules;
use App\Support\SiteLanguages;
use Illuminate\Support\Collection;

final class PromotionAuditService
{
    /**
     * @return array{items: list<array<string, mixed>>, blockers: list<array<string, mixed>>}
     */
    public function audit(): array
    {
        $locales = array_values(array_map(
            static fn (array $row) => strtolower((string) $row['code']),
            SiteLanguages::all()
        ));
        if ($locales === []) {
            $locales = [SiteLanguages::defaultCode()];
        }

        $base = rtrim((string) config('promotion.public_site_url'), '/');
        $items = [];

        if (FeatureModules::enabled('blog')) {
            $posts = BlogPost::query()->with('seoMetas')->orderByDesc('id')->limit(500)->get();
            foreach ($posts as $post) {
                foreach ($locales as $locale) {
                    $items[] = $this->itemFor(
                        'blog-post',
                        (int) $post->id,
                        (string) $post->slug,
                        $locale,
                        $post->status,
                        $post->seoMetas,
                        $base.'/'.$locale.'/blog/'.$post->slug.'/'
                    );
                }
            }
        }

        if (FeatureModules::enabled('projects')) {
            $projects = Project::query()->with('seoMetas')->orderByDesc('id')->limit(500)->get();
            foreach ($projects as $project) {
                foreach ($locales as $locale) {
                    $items[] = $this->itemFor(
                        'project',
                        (int) $project->id,
                        (string) $project->slug,
                        $locale,
                        (string) $project->status,
                        $project->seoMetas,
                        $base.'/'.$locale.'/portfolio/'.$project->slug.'/'
                    );
                }
            }
        }

        if (FeatureModules::enabled('services')) {
            $services = Service::query()->with('seoMetas')->orderByDesc('id')->limit(500)->get();
            foreach ($services as $service) {
                foreach ($locales as $locale) {
                    $published = $service->is_published ? 'published' : 'draft';
                    $items[] = $this->itemFor(
                        'service',
                        (int) $service->id,
                        (string) $service->slug,
                        $locale,
                        $published,
                        $service->seoMetas,
                        $base.'/'.$locale.'/services/'.$service->slug.'/'
                    );
                }
            }
        }

        return [
            'items' => $items,
            'blockers' => $this->codeBlockers($base),
        ];
    }

    /**
     * @param  Collection<int, \App\Models\SeoMeta>  $metas
     * @return array<string, mixed>
     */
    private function itemFor(
        string $type,
        int $id,
        string $slug,
        string $locale,
        string $status,
        Collection $metas,
        string $publicUrl,
    ): array {
        $meta = $metas->first(fn ($m) => strtolower((string) $m->locale) === $locale);
        $gaps = [];

        if ($meta === null) {
            $gaps[] = ['code' => 'missing_seo_row', 'class' => 'auto'];
        } else {
            if (! filled($meta->meta_title)) {
                $gaps[] = ['code' => 'empty_meta_title', 'class' => 'auto'];
            }
            if (! filled($meta->meta_description)) {
                $gaps[] = ['code' => 'empty_meta_description', 'class' => 'auto'];
            }
            if (! filled($meta->og_image)) {
                $gaps[] = ['code' => 'missing_og_image', 'class' => 'auto'];
            }
            if (! filled($meta->twitter_card)) {
                $gaps[] = ['code' => 'missing_twitter_card', 'class' => 'auto'];
            }
            if (filled($meta->meta_title) && filled($meta->meta_description) && $status === 'draft') {
                $gaps[] = ['code' => 'unpublished', 'class' => 'ask'];
            }
        }

        return [
            'type' => $type,
            'id' => $id,
            'slug' => $slug,
            'locale' => $locale,
            'status' => $status,
            'public_url' => $publicUrl,
            'gaps' => $gaps,
            'has_seo_row' => $meta !== null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function codeBlockers(string $base): array
    {
        $blockers = [];
        if ($base === '' || str_contains($base, 'localhost') || str_contains($base, 'example.com')) {
            $blockers[] = [
                'code' => 'marketing_site_url',
                'class' => 'code',
                'message' => 'Set MARKETING_SITE_URL (or APP_URL) to the public marketing origin matching VITE_SITE_URL.',
            ];
        }
        if (! FeatureModules::enabled('seo')) {
            $blockers[] = [
                'code' => 'seo_module_disabled',
                'class' => 'code',
                'message' => 'features.modules.seo is false; promotion apply cannot write SeoMeta until enabled.',
            ];
        }

        return $blockers;
    }
}
