<?php

namespace App\Services\Sitemap;

use App\Models\BlogPost;
use App\Models\Page;
use App\Models\Project;
use App\Models\Service;
use App\Services\Appearance\DynamicTagRegistry;
use App\Services\ContentTypes\ContentTypeDefinition;
use App\Services\ContentTypes\ContentTypeRegistry;
use App\Support\CacheKey;
use App\Support\FeatureModules;
use App\Support\ProjectSettingsStore;
use App\Support\SiteLanguages;
use App\Support\StaticHomepage;
use App\Support\TranslatableContentPresenter;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Builds locale-prefixed sitemap.xml with lastmod and reciprocal hreflang.
 */
final class SitemapGenerator
{
    private const CACHE_TTL_SECONDS = 600;

    public function __construct(
        private readonly ContentTypeRegistry $contentTypes,
    ) {}

    public function siteOrigin(): ?string
    {
        $origin = rtrim((string) config('promotion.public_site_url'), '/');
        if ($origin === '') {
            return null;
        }

        return $origin;
    }

    public function indexingEnabled(): bool
    {
        $settings = ProjectSettingsStore::load();

        return filter_var($settings['search_engine_indexing'] ?? true, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return list<string>
     */
    public function allowedLocales(): array
    {
        /** @var list<string> $ui */
        $ui = array_values(array_filter(array_map(
            static fn ($c) => strtolower(trim((string) $c)),
            (array) config('sitemap.ui_locales', ['en', 'ar']),
        )));
        $uiSet = array_fill_keys($ui, true);

        $codes = [];
        foreach (SiteLanguages::all() as $row) {
            $code = strtolower((string) ($row['code'] ?? ''));
            if ($code !== '' && isset($uiSet[$code])) {
                $codes[] = $code;
            }
        }

        if ($codes === []) {
            return $ui !== [] ? $ui : ['en'];
        }

        return array_values(array_unique($codes));
    }

    public function toXml(): string
    {
        if (! $this->indexingEnabled()) {
            return $this->emptyUrlset();
        }

        $origin = $this->siteOrigin();
        if ($origin === null) {
            return $this->emptyUrlset();
        }

        $addonVersions = $this->addonVersionMap();
        if (in_array(null, $addonVersions, true)) {
            return $this->build($origin);
        }

        $locales = $this->allowedLocales();
        $modules = [
            'blog' => FeatureModules::enabled('blog'),
            'pages' => FeatureModules::enabled('pages'),
            'projects' => FeatureModules::enabled('projects'),
            'services' => FeatureModules::enabled('services'),
        ];
        $key = 'sitemap:xml:'
            .CacheKey::versionedMany(
                [BlogPost::class, Project::class, Service::class],
                [Page::PUBLIC_CACHE_VERSION_KEY],
            )
            .':'.md5((string) json_encode([
                'langs' => $locales,
                'default' => SiteLanguages::defaultCode(),
                'indexing' => '1',
                'addons' => $addonVersions,
                'modules' => $modules,
                'site' => $origin,
            ]));

        return Cache::remember($key, self::CACHE_TTL_SECONDS, fn (): string => $this->build($origin));
    }

    private function emptyUrlset(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"/>'."\n";
    }

    /**
     * @return array<string, string|null>
     */
    private function addonVersionMap(): array
    {
        $versions = [];
        foreach ($this->contentTypes->all() as $definition) {
            if ($this->isBuiltInKey($definition->key())) {
                continue;
            }
            $versions[$definition->key()] = $definition->publicCacheVersion();
        }

        return $versions;
    }

    private function isBuiltInKey(string $key): bool
    {
        return in_array($key, ['page', 'blog_post', 'project', 'service'], true);
    }

    private function build(string $origin): string
    {
        $locales = $this->allowedLocales();
        $default = SiteLanguages::defaultCode();
        if (! in_array($default, $locales, true)) {
            $default = $locales[0] ?? 'en';
        }

        /** @var array<string, array<string, ?CarbonInterface>> $clusters path => [locale => lastmod] */
        $clusters = [];

        $this->addPath($clusters, '/', $locales, $this->homeLastmods($locales));

        foreach ($this->contentTypes->all() as $definition) {
            $this->addDefinitionRecords($clusters, $definition, $locales);
        }

        return $this->render($origin, $clusters, $default);
    }

    /**
     * @param  list<string>  $locales
     * @return array<string, ?CarbonInterface>
     */
    private function homeLastmods(array $locales): array
    {
        $lastmod = null;
        if (StaticHomepage::showOnFront() === StaticHomepage::SHOW_PAGE) {
            $id = StaticHomepage::pageOnFrontId();
            if ($id !== null && Schema::hasTable('pages')) {
                $page = Page::query()->find($id);
                if ($page instanceof Page && $page->status === Page::STATUS_PUBLISHED) {
                    $lastmod = $page->updated_at;
                }
            }
        }

        $out = [];
        foreach ($locales as $locale) {
            $out[$locale] = $lastmod;
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, ?CarbonInterface>>  $clusters
     * @param  list<string>  $locales
     */
    private function addDefinitionRecords(array &$clusters, ContentTypeDefinition $definition, array $locales): void
    {
        $key = $definition->key();
        $query = $definition->publishedQuery();
        if ($key === 'page') {
            $query->where('exclude_from_search', false);
        }

        $query->with('translations')->orderBy('id')->chunkById(200, function ($records) use (&$clusters, $definition, $locales, $key): void {
            foreach ($records as $record) {
                if (! $record instanceof Model) {
                    continue;
                }
                $path = $definition->linkPath($record);
                if ($path === '') {
                    continue;
                }
                $path = $this->normalizeLogicalPath($path);
                $localeLastmods = [];
                foreach ($locales as $locale) {
                    if (! $this->recordHasLocale($definition, $record, $locale)) {
                        continue;
                    }
                    $localeLastmods[$locale] = $this->lastmodForLocale($record, $locale);
                }
                if ($localeLastmods === []) {
                    continue;
                }
                $this->addPath($clusters, $path, array_keys($localeLastmods), $localeLastmods);

                // Front page is also emitted as `/` above; drop duplicate `/` from page inventory when merged.
                if ($key === 'page' && $path === '/') {
                    // already merged via addPath
                }
            }
        });
    }

    private function recordHasLocale(ContentTypeDefinition $definition, Model $record, string $locale): bool
    {
        return match ($definition->key()) {
            'page' => $record instanceof Page && TranslatableContentPresenter::hasPageContentForLocale($record, $locale),
            'blog_post' => $record instanceof BlogPost && TranslatableContentPresenter::hasBlogPostContentForLocale($record, $locale),
            'project' => $record instanceof Project && TranslatableContentPresenter::hasProjectContentForLocale($record, $locale),
            'service' => $record instanceof Service && TranslatableContentPresenter::hasServiceContentForLocale($record, $locale),
            default => $this->addonHasLocale($definition, $record, $locale),
        };
    }

    private function addonHasLocale(ContentTypeDefinition $definition, Model $record, string $locale): bool
    {
        $values = $definition->values($record, $locale);
        $title = is_scalar($values[DynamicTagRegistry::POST_TITLE] ?? null)
            ? trim((string) $values[DynamicTagRegistry::POST_TITLE])
            : '';

        return $title !== '';
    }

    private function lastmodForLocale(Model $record, string $locale): ?CarbonInterface
    {
        $parent = $record->updated_at;
        if (! $record->relationLoaded('translations')) {
            if (! method_exists($record, 'translations')) {
                return $parent instanceof CarbonInterface ? $parent : null;
            }
            $record->load('translations');
        }

        $row = $record->translations->first(
            static fn ($t) => strtolower((string) $t->locale) === $locale
        );
        $translationUpdated = $row?->updated_at instanceof CarbonInterface ? $row->updated_at : null;

        if ($parent instanceof CarbonInterface && $translationUpdated instanceof CarbonInterface) {
            return $parent->greaterThan($translationUpdated) ? $parent : $translationUpdated;
        }

        if ($translationUpdated instanceof CarbonInterface) {
            return $translationUpdated;
        }

        return $parent instanceof CarbonInterface ? $parent : null;
    }

    /**
     * @param  array<string, array<string, ?CarbonInterface>>  $clusters
     * @param  list<string>  $locales
     * @param  array<string, ?CarbonInterface>  $localeLastmods
     */
    private function addPath(array &$clusters, string $path, array $locales, array $localeLastmods): void
    {
        $path = $this->normalizeLogicalPath($path);
        if (! isset($clusters[$path])) {
            $clusters[$path] = [];
        }
        foreach ($locales as $locale) {
            $clusters[$path][$locale] = $localeLastmods[$locale] ?? $clusters[$path][$locale] ?? null;
        }
    }

    private function normalizeLogicalPath(string $path): string
    {
        $path = '/'.ltrim(trim($path), '/');
        if ($path === '/') {
            return '/';
        }
        // Prefer CmsPublicPaths trailing-slash form.
        if (! str_ends_with($path, '/')) {
            $path .= '/';
        }

        return $path;
    }

    /**
     * @param  array<string, array<string, ?CarbonInterface>>  $clusters
     */
    private function render(string $origin, array $clusters, string $default): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"'
            .' xmlns:xhtml="http://www.w3.org/1999/xhtml">'."\n";

        ksort($clusters);
        foreach ($clusters as $path => $localeMap) {
            ksort($localeMap);
            $localeCodes = array_keys($localeMap);
            foreach ($localeMap as $locale => $lastmod) {
                $loc = $this->absoluteUrl($origin, $locale, $path);
                $xml .= "  <url>\n";
                $xml .= '    <loc>'.$this->escape($loc)."</loc>\n";
                if ($lastmod instanceof CarbonInterface) {
                    $xml .= '    <lastmod>'.$this->escape($lastmod->toIso8601String())."</lastmod>\n";
                }
                if (count($localeCodes) > 1) {
                    foreach ($localeCodes as $alt) {
                        $href = $this->absoluteUrl($origin, $alt, $path);
                        $xml .= '    <xhtml:link rel="alternate" hreflang="'.$this->escape($alt).'" href="'.$this->escape($href).'"/>'."\n";
                    }
                    if (in_array($default, $localeCodes, true)) {
                        $href = $this->absoluteUrl($origin, $default, $path);
                        $xml .= '    <xhtml:link rel="alternate" hreflang="x-default" href="'.$this->escape($href).'"/>'."\n";
                    }
                }
                $xml .= "  </url>\n";
            }
        }

        $xml .= '</urlset>'."\n";

        return $xml;
    }

    private function absoluteUrl(string $origin, string $locale, string $path): string
    {
        if ($path === '/') {
            return $origin.'/'.$locale.'/';
        }

        return $origin.'/'.$locale.rtrim($path, '/').'/';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
