<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduledPublishVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_future_published_at_hides_page_from_public_api(): void
    {
        $page = Page::query()->create([
            'title' => 'Scheduled page',
            'slug' => 'scheduled-page',
            'status' => Page::STATUS_PUBLISHED,
            'published_at' => now()->addHour(),
            'sections' => [],
            'exclude_from_search' => false,
        ]);

        $this->getJson('/api/public/pages/'.$page->slug)->assertNotFound();
        $list = $this->getJson('/api/public/pages')->assertOk()->json();
        $ids = collect(is_array($list) ? $list : [])->pluck('id')->all();
        $this->assertNotContains($page->id, $ids);

        $page->published_at = now()->subMinute();
        $page->save();
        Page::bumpPublicCacheVersion();

        $this->getJson('/api/public/pages/'.$page->slug)->assertOk()->assertJsonPath('slug', 'scheduled-page');
    }

    public function test_release_scheduled_command_bumps_when_due(): void
    {
        Page::query()->create([
            'title' => 'Just due',
            'slug' => 'just-due',
            'status' => Page::STATUS_PUBLISHED,
            'published_at' => now()->subSeconds(30),
            'sections' => [],
        ]);

        $before = Page::publicCacheVersion();
        $this->artisan('content:release-scheduled')->assertSuccessful();
        $this->assertGreaterThan($before, Page::publicCacheVersion());
    }
}
