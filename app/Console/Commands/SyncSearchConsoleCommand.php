<?php

namespace App\Console\Commands;

use App\Models\BlogPost;
use App\Models\Project;
use App\Models\SearchInsight;
use App\Models\Service;
use App\Support\FeatureModules;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Pulls GSC page+query metrics when google/apiclient is installed and credentials are set.
 * Otherwise exits 0 with a skip message (forks without GSC stay healthy).
 */
class SyncSearchConsoleCommand extends Command
{
    protected $signature = 'promotion:sync-search-console
        {--days=28 : Lookback window in days}';

    protected $description = 'Pull Google Search Console page+query metrics into search_insights (skips if not configured)';

    public function handle(): int
    {
        if (! FeatureModules::enabled('promotion')) {
            $this->warn('features.modules.promotion is disabled; skipping.');

            return self::SUCCESS;
        }

        $property = config('promotion.gsc.property');
        $credentials = config('promotion.gsc.credentials_json');

        if (! is_string($property) || trim($property) === '') {
            $this->info('GOOGLE_SEARCH_CONSOLE_PROPERTY unset; skipping GSC sync.');

            return self::SUCCESS;
        }
        if (! is_string($credentials) || trim($credentials) === '' || ! is_readable($credentials)) {
            $this->info('GOOGLE_SEARCH_CONSOLE_CREDENTIALS missing or unreadable; skipping GSC sync.');

            return self::SUCCESS;
        }

        if (! class_exists(\Google\Client::class) || ! class_exists(\Google\Service\SearchConsole::class)) {
            $this->warn('Package google/apiclient is not installed. Run: composer require google/apiclient');

            return self::SUCCESS;
        }

        $days = max(1, min(90, (int) $this->option('days')));
        $end = Carbon::yesterday();
        $start = $end->copy()->subDays($days - 1);

        try {
            $client = new \Google\Client;
            $client->setAuthConfig($credentials);
            $client->addScope(\Google\Service\SearchConsole::WEBMASTERS_READONLY);
            $service = new \Google\Service\SearchConsole($client);

            $request = new \Google\Service\SearchConsole\SearchAnalyticsQueryRequest;
            $request->setStartDate($start->toDateString());
            $request->setEndDate($end->toDateString());
            $request->setDimensions(['page', 'query']);
            $request->setRowLimit(25000);

            $response = $service->searchanalytics->query($property, $request);
            $rows = $response->getRows() ?? [];
        } catch (\Throwable $e) {
            $this->error('GSC sync failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $upserted = 0;
        foreach ($rows as $row) {
            $keys = $row->getKeys() ?? [];
            $pageUrl = (string) ($keys[0] ?? '');
            $query = (string) ($keys[1] ?? '');
            if ($pageUrl === '') {
                continue;
            }

            $mapped = $this->mapUrlToContent($pageUrl);

            SearchInsight::query()->updateOrCreate(
                [
                    'page_url' => mb_substr($pageUrl, 0, 2048),
                    'query' => mb_substr($query, 0, 512),
                    'window_start' => $start->toDateString(),
                    'window_end' => $end->toDateString(),
                ],
                [
                    'locale' => $mapped['locale'],
                    'clicks' => (int) $row->getClicks(),
                    'impressions' => (int) $row->getImpressions(),
                    'ctr' => $row->getCtr(),
                    'position' => $row->getPosition(),
                    'content_type' => $mapped['content_type'],
                    'content_id' => $mapped['content_id'],
                ]
            );
            $upserted++;
        }

        $this->info("Upserted {$upserted} search insight row(s).");

        return self::SUCCESS;
    }

    /**
     * @return array{locale: ?string, content_type: ?string, content_id: ?int}
     */
    private function mapUrlToContent(string $url): array
    {
        $path = parse_url($url, PHP_URL_PATH) ?: '';
        $path = '/'.ltrim($path, '/');

        if (! preg_match('#^/([a-z]{2})/(blog|portfolio|work|services)/([^/]+)/?#i', $path, $m)) {
            return ['locale' => null, 'content_type' => null, 'content_id' => null];
        }

        $locale = strtolower($m[1]);
        $section = strtolower($m[2]);
        $slug = $m[3];

        if ($section === 'blog') {
            $id = BlogPost::query()->where('slug', $slug)->value('id');

            return [
                'locale' => $locale,
                'content_type' => $id ? 'blog-post' : null,
                'content_id' => $id ? (int) $id : null,
            ];
        }
        if ($section === 'portfolio' || $section === 'work') {
            $id = Project::query()->where('slug', $slug)->value('id');

            return [
                'locale' => $locale,
                'content_type' => $id ? 'project' : null,
                'content_id' => $id ? (int) $id : null,
            ];
        }

        $id = Service::query()->where('slug', $slug)->value('id');

        return [
            'locale' => $locale,
            'content_type' => $id ? 'service' : null,
            'content_id' => $id ? (int) $id : null,
        ];
    }
}
