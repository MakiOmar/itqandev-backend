<?php

namespace App\Http\Controllers\Api\Promotion;

use App\Http\Controllers\Controller;
use App\Models\BlogPost;
use App\Models\PromotionProposal;
use App\Models\Project;
use App\Models\SearchInsight;
use App\Models\Service;
use App\Services\ActivityLogService;
use App\Services\HtmlSanitizerService;
use App\Services\ModelResolverService;
use App\Services\PromotionAuditService;
use App\Services\PromotionSeoApplyService;
use App\Support\FeatureModules;
use App\Support\PromotionTokenGate;
use App\Support\SiteLanguages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PromotionController extends Controller
{
    public function __construct(
        protected PromotionAuditService $auditService,
        protected PromotionSeoApplyService $seoApplyService,
        protected ModelResolverService $modelResolver,
        protected HtmlSanitizerService $sanitizer,
    ) {}

    public function audit(Request $request): JsonResponse
    {
        PromotionTokenGate::assertCan($request, PromotionTokenGate::READ);

        return response()->json([
            'success' => true,
            'data' => $this->auditService->audit(),
        ]);
    }

    public function applySeo(Request $request): JsonResponse
    {
        PromotionTokenGate::assertCan($request, PromotionTokenGate::APPLY);
        $this->authorize('update', new \App\Models\SeoMeta);

        $data = $request->validate([
            'type' => ['required', 'string', Rule::in($this->modelResolver->getSupportedTypes())],
            'id' => ['required', 'integer', 'min:1'],
            'locale' => ['required_without:locales', 'nullable', 'string', 'max:16'],
            'fields' => ['required_without:locales', 'nullable', 'array'],
            'locales' => ['required_without:locale', 'nullable', 'array', 'min:1'],
            'dry_run' => ['sometimes', 'boolean'],
        ]);

        $dryRun = (bool) ($data['dry_run'] ?? $request->boolean('dry_run'));
        $batches = $this->normalizeSeoLocaleBatches($data);

        if (count($batches) === 1) {
            $only = $batches[0];
            $result = $this->seoApplyService->apply(
                $request,
                $data['type'],
                (int) $data['id'],
                $only['locale'],
                $only['fields'],
                $dryRun,
            );
            $status = ($result['status'] ?? '') === 'approval_required' ? 409 : 200;

            return response()->json(['success' => true, 'data' => $result], $status);
        }

        $results = [];
        $anyApproval = false;
        foreach ($batches as $batch) {
            $result = $this->seoApplyService->apply(
                $request,
                $data['type'],
                (int) $data['id'],
                $batch['locale'],
                $batch['fields'],
                $dryRun,
            );
            if (($result['status'] ?? '') === 'approval_required') {
                $anyApproval = true;
            }
            $results[] = array_merge(['locale' => $batch['locale']], $result);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'status' => $anyApproval ? 'partial_approval_required' : 'applied',
                'results' => $results,
            ],
        ], $anyApproval ? 409 : 200);
    }

    public function upsertDraft(Request $request): JsonResponse
    {
        PromotionTokenGate::assertCan($request, PromotionTokenGate::APPLY);

        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(['blog-post', 'project', 'service'])],
            'id' => ['nullable', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
            'summary' => ['nullable', 'string', 'max:2048'],
            'excerpt' => ['nullable', 'string', 'max:1024'],
            'content' => ['nullable', 'string'],
            'description' => ['nullable', 'string'],
            'content_locale' => ['nullable', 'string', 'max:16'],
            'translations' => ['nullable', 'array'],
            'translations.*.locale' => ['required', 'string', 'max:16'],
            'translations.*.title' => ['nullable', 'string', 'max:255'],
            'translations.*.name' => ['nullable', 'string', 'max:255'],
            'translations.*.excerpt' => ['nullable', 'string', 'max:1024'],
            'translations.*.summary' => ['nullable', 'string', 'max:2048'],
            'translations.*.short_description' => ['nullable', 'string', 'max:512'],
            'translations.*.content' => ['nullable', 'string'],
            'translations.*.description' => ['nullable', 'string'],
            'dry_run' => ['sometimes', 'boolean'],
        ]);

        $type = $data['type'];
        if ($type === 'blog-post' && ! FeatureModules::enabled('blog')) {
            abort(403, 'Blog module disabled.');
        }
        if ($type === 'project' && ! FeatureModules::enabled('projects')) {
            abort(403, 'Projects module disabled.');
        }
        if ($type === 'service' && ! FeatureModules::enabled('services')) {
            abort(403, 'Services module disabled.');
        }

        if ($request->boolean('dry_run')) {
            return response()->json([
                'success' => true,
                'data' => ['status' => 'dry_run', 'payload' => $data],
            ]);
        }

        $locale = SiteLanguages::normalizeContentLocale($data['content_locale'] ?? null);
        $slug = $data['slug'] ?? Str::slug($data['title']);
        $translations = $data['translations'] ?? null;
        unset($data['translations']);

        $model = match ($type) {
            'blog-post' => $this->upsertBlogDraft($request, $data, $slug, $locale),
            'project' => $this->upsertProjectDraft($request, $data, $slug, $locale),
            'service' => $this->upsertServiceDraft($request, $data, $slug, $locale),
        };

        if (is_array($translations)) {
            match ($type) {
                'blog-post' => $this->syncBlogDraftTranslations($model, $translations),
                'project' => $this->syncProjectDraftTranslations($model, $translations),
                'service' => $this->syncServiceDraftTranslations($model, $translations),
            };
        }

        $model->load('translations');

        ActivityLogService::record('promotion.draft_upserted', $model, [
            'type' => $type,
            'id' => $model->getKey(),
            'translation_locales' => $model->translations->pluck('locale')->values()->all(),
        ], $request);

        return response()->json([
            'success' => true,
            'data' => [
                'status' => 'saved',
                'type' => $type,
                'id' => $model->getKey(),
                'slug' => $model->slug ?? null,
                'content_locale' => $model->content_locale ?? $locale,
                'translations' => $model->translations,
            ],
        ]);
    }

    public function storeProposal(Request $request): JsonResponse
    {
        PromotionTokenGate::assertCan($request, PromotionTokenGate::APPLY);
        $this->authorize('create', PromotionProposal::class);

        $data = $request->validate([
            'target_type' => ['required', 'string', 'max:64'],
            'target_id' => ['required', 'integer', 'min:1'],
            'locale' => ['nullable', 'string', 'max:16'],
            'action' => ['required', 'string', Rule::in(['seo_overwrite', 'publish', 'schema', 'canonical', 'settings'])],
            'payload' => ['nullable', 'array'],
        ]);

        $proposal = PromotionProposal::query()->create([
            'user_id' => $request->user()->id,
            'proposer_token_id' => PromotionTokenGate::currentTokenId($request),
            'target_type' => $data['target_type'],
            'target_id' => $data['target_id'],
            'locale' => isset($data['locale']) ? strtolower(trim($data['locale'])) : null,
            'action' => $data['action'],
            'payload' => $data['payload'] ?? [],
            'status' => 'pending',
        ]);

        ActivityLogService::record('promotion.proposal_created', $proposal, [
            'action' => $proposal->action,
        ], $request);

        return response()->json(['success' => true, 'data' => $proposal], 201);
    }

    public function listProposals(Request $request): JsonResponse
    {
        PromotionTokenGate::assertCan($request, PromotionTokenGate::READ);
        $this->authorize('viewAny', PromotionProposal::class);

        $status = $request->query('status');
        $q = PromotionProposal::query()->orderByDesc('id');
        if (is_string($status) && $status !== '') {
            $q->where('status', $status);
        }

        return response()->json([
            'success' => true,
            'data' => $q->paginate(min(100, max(1, (int) $request->query('per_page', 20)))),
        ]);
    }

    public function approveProposal(Request $request, PromotionProposal $proposal): JsonResponse
    {
        PromotionTokenGate::assertCan($request, PromotionTokenGate::PUBLISH);
        $this->authorize('approve', $proposal);

        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(['approve', 'reject'])],
        ]);

        $tokenId = PromotionTokenGate::currentTokenId($request);
        if (
            $tokenId !== null
            && $proposal->proposer_token_id !== null
            && (int) $proposal->proposer_token_id === (int) $tokenId
        ) {
            abort(403, 'A token cannot approve its own proposal.');
        }

        if ($proposal->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Proposal is not pending.',
            ], 409);
        }

        $proposal->status = $data['decision'] === 'approve' ? 'approved' : 'rejected';
        $proposal->reviewed_by = $request->user()->id;
        $proposal->reviewed_at = now();
        $proposal->save();

        ActivityLogService::record(
            $proposal->status === 'approved' ? 'promotion.proposal_approved' : 'promotion.proposal_rejected',
            $proposal,
            [],
            $request
        );

        return response()->json(['success' => true, 'data' => $proposal]);
    }

    public function applyProposal(Request $request, PromotionProposal $proposal): JsonResponse
    {
        PromotionTokenGate::assertCan($request, PromotionTokenGate::PUBLISH);
        $this->authorize('apply', $proposal);

        if ($proposal->status !== 'approved') {
            return response()->json([
                'success' => false,
                'message' => 'Proposal must be approved before apply.',
            ], 409);
        }

        DB::transaction(function () use ($request, $proposal) {
            $this->executeProposal($request, $proposal);
            $proposal->status = 'applied';
            $proposal->save();
        });

        ActivityLogService::record('promotion.proposal_applied', $proposal, [], $request);

        return response()->json(['success' => true, 'data' => $proposal->fresh()]);
    }

    public function insights(Request $request): JsonResponse
    {
        PromotionTokenGate::assertCan($request, PromotionTokenGate::READ);

        $q = SearchInsight::query()->orderByDesc('impressions');
        if ($request->filled('locale')) {
            $q->where('locale', strtolower((string) $request->query('locale')));
        }
        if ($request->filled('query')) {
            $q->where('query', 'like', '%'.$request->query('query').'%');
        }

        return response()->json([
            'success' => true,
            'data' => $q->paginate(min(100, max(1, (int) $request->query('per_page', 25)))),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function upsertBlogDraft(Request $request, array $data, string $slug, ?string $locale): BlogPost
    {
        $this->authorize('create', BlogPost::class);
        $id = $data['id'] ?? null;
        if ($id) {
            $post = BlogPost::query()->findOrFail($id);
            $this->authorize('update', $post);
        } else {
            $post = new BlogPost;
            $post->author_id = $request->user()->id;
        }

        $post->title = $data['title'];
        $post->slug = $this->uniqueSlug('blog_posts', $slug, $post->id);
        $post->excerpt = isset($data['excerpt'])
            ? $this->sanitizer->stripAll((string) $data['excerpt'])
            : $post->excerpt;
        if (isset($data['content'])) {
            $post->content = $this->sanitizer->sanitize((string) $data['content']);
        }
        $post->status = 'draft';
        $post->content_locale = $locale;
        $post->save();

        return $post;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function upsertProjectDraft(Request $request, array $data, string $slug, ?string $locale): Project
    {
        $this->authorize('create', Project::class);
        $id = $data['id'] ?? null;
        if ($id) {
            $project = Project::query()->findOrFail($id);
            $this->authorize('update', $project);
        } else {
            $project = new Project;
        }

        $project->title = $data['title'];
        $project->slug = $this->uniqueSlug('projects', $slug, $project->id);
        $project->summary = $data['summary'] ?? $data['excerpt'] ?? $project->summary ?? '';
        if (isset($data['description']) || isset($data['content'])) {
            $project->description = $this->sanitizer->sanitize(
                (string) ($data['description'] ?? $data['content'] ?? '')
            );
        }
        $project->status = 'draft';
        $project->content_locale = $locale;
        $project->save();

        return $project;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function upsertServiceDraft(Request $request, array $data, string $slug, ?string $locale): Service
    {
        $this->authorize('create', Service::class);
        $id = $data['id'] ?? null;
        if ($id) {
            $service = Service::query()->findOrFail($id);
            $this->authorize('update', $service);
        } else {
            $service = new Service;
        }

        $service->name = $data['title'];
        $service->slug = $this->uniqueSlug('services', $slug, $service->id);
        $service->short_description = $data['summary'] ?? $data['excerpt'] ?? $service->short_description;
        if (isset($data['description']) || isset($data['content'])) {
            $service->description = $this->sanitizer->sanitize(
                (string) ($data['description'] ?? $data['content'] ?? '')
            );
        }
        $service->is_published = false;
        if (\Illuminate\Support\Facades\Schema::hasColumn('services', 'content_locale')) {
            $service->content_locale = $locale;
        }
        $service->save();

        return $service;
    }

    private function uniqueSlug(string $table, string $slug, ?int $ignoreId): string
    {
        $base = Str::slug($slug) ?: 'item';
        $candidate = $base;
        $i = 2;
        while (
            DB::table($table)
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->where('slug', $candidate)
                ->exists()
        ) {
            $candidate = $base.'-'.$i;
            $i++;
        }

        return $candidate;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{locale: string, fields: array<string, mixed>}>
     */
    private function normalizeSeoLocaleBatches(array $data): array
    {
        if (isset($data['locales']) && is_array($data['locales']) && $data['locales'] !== []) {
            $batches = [];
            $isList = array_is_list($data['locales']);
            foreach ($data['locales'] as $key => $row) {
                if ($isList) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $locale = strtolower(trim((string) ($row['locale'] ?? '')));
                    $fields = is_array($row['fields'] ?? null) ? $row['fields'] : [];
                } else {
                    $locale = strtolower(trim((string) $key));
                    $fields = is_array($row) ? $row : [];
                    if (isset($fields['fields']) && is_array($fields['fields'])) {
                        $fields = $fields['fields'];
                    }
                }
                if ($locale === '' || $fields === []) {
                    continue;
                }
                $batches[] = ['locale' => $locale, 'fields' => $fields];
            }
            if ($batches === []) {
                abort(422, 'locales must include at least one locale with fields.');
            }

            return $batches;
        }

        return [[
            'locale' => strtolower(trim((string) $data['locale'])),
            'fields' => is_array($data['fields'] ?? null) ? $data['fields'] : [],
        ]];
    }

    /**
     * @param  array<int, array<string, mixed>>  $translations
     */
    private function syncBlogDraftTranslations(BlogPost $post, array $translations): void
    {
        $post->refresh();
        $secondaryCodes = SiteLanguages::secondaryLocaleCodesForContent($post->content_locale);
        if ($secondaryCodes === []) {
            return;
        }
        $allowed = array_flip($secondaryCodes);
        $post->translations()->whereNotIn('locale', array_keys($allowed))->delete();

        foreach ($translations as $row) {
            if (! is_array($row)) {
                continue;
            }
            $locale = strtolower(trim((string) ($row['locale'] ?? '')));
            if ($locale === '' || ! isset($allowed[$locale])) {
                continue;
            }

            $title = isset($row['title']) ? trim((string) $row['title']) : '';
            $excerpt = isset($row['excerpt']) ? trim((string) $row['excerpt']) : '';
            $content = isset($row['content']) ? trim((string) $row['content']) : '';

            if ($title === '' && $excerpt === '' && $content === '') {
                $post->translations()->where('locale', $locale)->delete();

                continue;
            }

            $post->translations()->updateOrCreate(
                ['locale' => $locale],
                [
                    'title' => $title !== '' ? $title : null,
                    'excerpt' => $excerpt !== '' ? $this->sanitizer->stripAll($excerpt) : null,
                    'content' => $content !== '' ? $this->sanitizer->sanitize($content) : null,
                ]
            );
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $translations
     */
    private function syncProjectDraftTranslations(Project $project, array $translations): void
    {
        $project->refresh();
        $secondaryCodes = SiteLanguages::secondaryLocaleCodesForContent($project->content_locale);
        if ($secondaryCodes === []) {
            return;
        }
        $allowed = array_flip($secondaryCodes);
        $project->translations()->whereNotIn('locale', array_keys($allowed))->delete();

        foreach ($translations as $row) {
            if (! is_array($row)) {
                continue;
            }
            $locale = strtolower(trim((string) ($row['locale'] ?? '')));
            if ($locale === '' || ! isset($allowed[$locale])) {
                continue;
            }

            $title = isset($row['title']) ? trim((string) $row['title']) : '';
            $summary = isset($row['summary'])
                ? trim((string) $row['summary'])
                : (isset($row['excerpt']) ? trim((string) $row['excerpt']) : '');
            $description = isset($row['description'])
                ? trim((string) $row['description'])
                : (isset($row['content']) ? trim((string) $row['content']) : '');

            if ($title === '' && $summary === '' && $description === '') {
                $project->translations()->where('locale', $locale)->delete();

                continue;
            }

            $project->translations()->updateOrCreate(
                ['locale' => $locale],
                [
                    'title' => $title !== '' ? $title : null,
                    'summary' => $summary !== '' ? $this->sanitizer->stripAll($summary) : null,
                    'description' => $description !== '' ? $this->sanitizer->sanitize($description) : null,
                ]
            );
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $translations
     */
    private function syncServiceDraftTranslations(Service $service, array $translations): void
    {
        $service->refresh();
        $secondaryCodes = SiteLanguages::secondaryLocaleCodesForContent($service->content_locale);
        if ($secondaryCodes === []) {
            return;
        }
        $allowed = array_flip($secondaryCodes);
        $service->translations()->whereNotIn('locale', array_keys($allowed))->delete();

        foreach ($translations as $row) {
            if (! is_array($row)) {
                continue;
            }
            $locale = strtolower(trim((string) ($row['locale'] ?? '')));
            if ($locale === '' || ! isset($allowed[$locale])) {
                continue;
            }

            $name = isset($row['name'])
                ? trim((string) $row['name'])
                : (isset($row['title']) ? trim((string) $row['title']) : '');
            $shortDescription = isset($row['short_description'])
                ? trim((string) $row['short_description'])
                : (isset($row['summary'])
                    ? trim((string) $row['summary'])
                    : (isset($row['excerpt']) ? trim((string) $row['excerpt']) : ''));
            $descriptionRaw = isset($row['description'])
                ? (string) $row['description']
                : (isset($row['content']) ? (string) $row['content'] : '');
            $description = trim($this->sanitizer->stripAll($descriptionRaw));

            if ($name === '' && $shortDescription === '' && $description === '') {
                $service->translations()->where('locale', $locale)->delete();

                continue;
            }

            $service->translations()->updateOrCreate(
                ['locale' => $locale],
                [
                    'name' => $name !== '' ? $name : null,
                    'short_description' => $shortDescription !== '' ? $shortDescription : null,
                    'description' => $description !== '' ? $description : null,
                ]
            );
        }
    }

    private function executeProposal(Request $request, PromotionProposal $proposal): void
    {
        $payload = is_array($proposal->payload) ? $proposal->payload : [];

        match ($proposal->action) {
            'publish' => $this->applyPublish($proposal),
            'seo_overwrite', 'canonical', 'schema' => $this->applySeoOverwrite($proposal, $payload),
            'settings' => abort(422, 'Settings proposals are not auto-applied; apply manually in admin.'),
            default => abort(422, 'Unknown proposal action.'),
        };
    }

    private function applyPublish(PromotionProposal $proposal): void
    {
        $type = $proposal->target_type;
        $id = (int) $proposal->target_id;

        if ($type === 'blog-post' || $type === 'blog_post') {
            $post = BlogPost::query()->findOrFail($id);
            $post->status = 'published';
            $post->published_at = $post->published_at ?? now();
            $post->save();

            return;
        }
        if ($type === 'project') {
            $project = Project::query()->findOrFail($id);
            $project->status = 'published';
            $project->published_at = $project->published_at ?? now();
            $project->save();

            return;
        }
        if ($type === 'service') {
            $service = Service::query()->findOrFail($id);
            $service->is_published = true;
            $service->save();

            return;
        }

        abort(422, 'Unsupported publish target.');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applySeoOverwrite(PromotionProposal $proposal, array $payload): void
    {
        if (! FeatureModules::enabled('seo')) {
            abort(403, 'SEO module disabled.');
        }

        $type = $proposal->target_type;
        $id = (int) $proposal->target_id;
        $locale = strtolower(trim((string) ($proposal->locale ?: SiteLanguages::defaultCode())));
        $model = $this->modelResolver->resolveModel($type, $id);

        $fields = [];
        foreach ([
            'meta_title',
            'meta_description',
            'canonical_url',
            'og_title',
            'og_description',
            'og_image',
            'twitter_card',
            'schema',
        ] as $key) {
            if (array_key_exists($key, $payload)) {
                $fields[$key] = $payload[$key];
            }
        }
        $fields['locale'] = $locale;

        $model->seoMetas()->updateOrCreate(
            ['locale' => $locale],
            $fields
        );
    }
}
