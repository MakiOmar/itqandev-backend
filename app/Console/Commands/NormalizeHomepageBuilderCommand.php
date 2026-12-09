<?php

namespace App\Console\Commands;

use App\Services\Appearance\HomepageBuilderService;
use App\Support\ProjectSettingsStore;
use Illuminate\Console\Command;

/**
 * Rewrites project_settings.homepage_builder through the same band normalizer used on save.
 * Idempotent: safe to re-run on already band-wrapped documents.
 */
class NormalizeHomepageBuilderCommand extends Command
{
    protected $signature = 'appearance:normalize-homepage
                            {--dry-run : Show whether the stored document would change without writing}';

    protected $description = 'Normalize Appearance homepage_builder sections into band → row → column trees';

    public function handle(HomepageBuilderService $homepage): int
    {
        $stored = ProjectSettingsStore::load();
        $raw = $stored[HomepageBuilderService::SETTINGS_KEY] ?? null;
        if (! is_array($raw)) {
            $raw = ['sections' => []];
        }

        $normalized = $homepage->normalizeDocument($raw);
        $changed = json_encode($raw) !== json_encode($normalized);

        if ($this->option('dry-run')) {
            $this->info($changed
                ? 'Would rewrite homepage_builder into band layout (document_version '.$normalized['document_version'].').'
                : 'homepage_builder is already normalized; nothing to do.');

            return self::SUCCESS;
        }

        if (! $changed) {
            $this->info('homepage_builder is already normalized; nothing to do.');

            return self::SUCCESS;
        }

        $homepage->save($normalized);
        $this->info('Normalized homepage_builder ('.count($normalized['sections']).' bands).');

        return self::SUCCESS;
    }
}
