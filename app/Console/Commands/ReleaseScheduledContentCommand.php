<?php

namespace App\Console\Commands;

use App\Models\BlogPost;
use App\Models\Page;
use Illuminate\Console\Command;

/**
 * Bumps public caches when scheduled publishes cross into the past minute.
 * Query-time publiclyVisible() remains the source of truth; this only clears stale negative caches.
 */
class ReleaseScheduledContentCommand extends Command
{
    protected $signature = 'content:release-scheduled';

    protected $description = 'Bump page/blog public caches when scheduled publishes become due';

    public function handle(): int
    {
        $windowStart = now()->subMinutes(2);
        $now = now();
        $bumped = false;

        $duePages = Page::query()
            ->where('status', Page::STATUS_PUBLISHED)
            ->whereNotNull('published_at')
            ->whereBetween('published_at', [$windowStart, $now])
            ->exists();
        if ($duePages) {
            Page::bumpPublicCacheVersion();
            $bumped = true;
        }

        $duePosts = BlogPost::query()
            ->where('status', 'published')
            ->whereNotNull('published_at')
            ->whereBetween('published_at', [$windowStart, $now])
            ->exists();
        if ($duePosts) {
            BlogPost::bumpPublicCacheVersion();
            $bumped = true;
        }

        if ($bumped) {
            $this->info('Public content caches bumped for newly due scheduled publishes.');
        } else {
            $this->info('No scheduled publishes became due in the last two minutes.');
        }

        return self::SUCCESS;
    }
}
