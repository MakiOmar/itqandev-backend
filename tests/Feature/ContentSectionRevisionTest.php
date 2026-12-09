<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\BuilderRevision;
use App\Models\Page;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContentSectionRevisionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * @return array<string, string>
     */
    private function editorHeaders(): array
    {
        $user = User::factory()->create();
        $user->assignRole('editor');

        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    public function test_page_section_update_snapshots_and_restore_round_trips(): void
    {
        $headers = $this->editorHeaders();
        $pageId = $this->withHeaders($headers)
            ->postJson('/api/v1/pages', [
                'title' => 'Revision page',
                'slug' => 'revision-page',
                'status' => 'draft',
                'sections' => [
                    [
                        'type' => 'layout',
                        'layout_width' => 'boxed',
                        'rows' => [[
                            'columns' => [[
                                'span' => ['mobile' => 12, 'tablet' => 12, 'desktop' => 12],
                                'blocks' => [['type' => 'heading', 'kind' => 'widget', 'settings' => ['text' => 'First']]],
                            ]],
                        ]],
                    ],
                ],
            ])
            ->assertCreated()
            ->json('id');

        $this->withHeaders($headers)
            ->putJson("/api/v1/pages/{$pageId}", [
                'sections' => [
                    [
                        'type' => 'layout',
                        'layout_width' => 'boxed',
                        'rows' => [[
                            'columns' => [[
                                'span' => ['mobile' => 12, 'tablet' => 12, 'desktop' => 12],
                                'blocks' => [['type' => 'heading', 'kind' => 'widget', 'settings' => ['text' => 'Second']]],
                            ]],
                        ]],
                    ],
                ],
            ])
            ->assertOk();

        $list = $this->withHeaders($headers)
            ->getJson("/api/v1/pages/{$pageId}/revisions")
            ->assertOk()
            ->json('data');
        $this->assertNotEmpty($list);
        $revisionId = (int) $list[0]['id'];

        $restored = $this->withHeaders($headers)
            ->postJson("/api/v1/pages/{$pageId}/revisions/{$revisionId}/restore")
            ->assertOk()
            ->json('data.sections');

        $page = Page::query()->findOrFail($pageId);
        $this->assertSame($restored, $page->sections);
        $blockText = data_get($page->sections, '0.rows.0.columns.0.blocks.0.settings.text');
        $this->assertSame('First', $blockText);
    }

    public function test_blog_post_section_revisions_and_foreign_revision_404(): void
    {
        $headers = $this->editorHeaders();
        $postId = $this->withHeaders($headers)
            ->postJson('/api/v1/blog-posts', [
                'title' => 'Revision post',
                'slug' => 'revision-post',
                'status' => 'draft',
                'sections' => [],
            ])
            ->assertCreated()
            ->json('id');

        $this->withHeaders($headers)
            ->putJson("/api/v1/blog-posts/{$postId}", [
                'sections' => [
                    [
                        'type' => 'layout',
                        'layout_width' => 'boxed',
                        'rows' => [[
                            'columns' => [[
                                'span' => ['mobile' => 12, 'tablet' => 12, 'desktop' => 12],
                                'blocks' => [['type' => 'paragraph', 'kind' => 'widget', 'settings' => ['text' => 'Body']]],
                            ]],
                        ]],
                    ],
                ],
            ])
            ->assertOk();

        $blogList = $this->withHeaders($headers)
            ->getJson("/api/v1/blog-posts/{$postId}/revisions")
            ->assertOk()
            ->json('data');
        $this->assertNotEmpty($blogList);

        $authorId = (int) User::query()->whereHas('roles', fn ($q) => $q->where('name', 'editor'))->value('id')
            ?: User::query()->value('id');
        $other = BlogPost::query()->create([
            'title' => 'Other',
            'slug' => 'other-post',
            'status' => 'draft',
            'author_id' => $authorId,
            'sections' => [],
        ]);
        $foreign = BuilderRevision::query()->create([
            'revisable_type' => BlogPost::class,
            'revisable_id' => $other->id,
            'document' => ['sections' => []],
            'created_by' => null,
        ]);

        $this->withHeaders($headers)
            ->postJson("/api/v1/blog-posts/{$postId}/revisions/{$foreign->id}/restore")
            ->assertNotFound();
    }

    public function test_page_revisions_require_auth(): void
    {
        $page = Page::query()->create([
            'title' => 'Auth page',
            'slug' => 'auth-page',
            'status' => 'draft',
            'sections' => [],
        ]);

        $this->getJson("/api/v1/pages/{$page->id}/revisions")->assertUnauthorized();
    }
}
