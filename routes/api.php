<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\MeController;
use App\Support\CorsAllowedOrigin;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => ['status' => 'ok'])->middleware('throttle:health');

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/contact', [\App\Http\Controllers\Api\ContactController::class, 'store'])->middleware('throttle:api');

/** Marketing site (no auth). Module gates mirror config/features.php. */
Route::prefix('public')->middleware('throttle:api')->group(function () {
    /** Verify Laravel + DB from browser, Vite proxy, or curl (no auth). */
    Route::get('ping', [\App\Http\Controllers\Api\PublicServerCheckController::class, 'ping']);

    Route::middleware('feature.module:projects')->group(function () {
        Route::get('projects', [\App\Http\Controllers\Api\PublicProjectController::class, 'index']);
        Route::get('projects/{slug}', [\App\Http\Controllers\Api\PublicProjectController::class, 'show'])
            ->where('slug', '[a-zA-Z0-9][a-zA-Z0-9-]{0,190}')
            ->middleware([
                \App\Http\Middleware\EnsureStatefulIfNoBearer::class,
                \App\Http\Middleware\OptionalMarketingApiUser::class,
            ]);
    });
    Route::middleware('feature.module:categories')->group(function () {
        Route::get('categories', [\App\Http\Controllers\Api\PublicCategoryController::class, 'index']);
    });
    Route::middleware('feature.module:testimonials')->group(function () {
        Route::get('testimonials', [\App\Http\Controllers\Api\PublicTestimonialController::class, 'index']);
    });
    Route::middleware('feature.module:services')->group(function () {
        Route::get('services', [\App\Http\Controllers\Api\PublicServiceController::class, 'index']);
    });
    Route::middleware('feature.module:blog')->group(function () {
        Route::get('blog-posts', [\App\Http\Controllers\Api\PublicBlogPostController::class, 'index']);
        Route::get('blog-posts/{slug}', [\App\Http\Controllers\Api\PublicBlogPostController::class, 'show'])
            ->where('slug', '[a-zA-Z0-9][a-zA-Z0-9-]{0,190}');
    });
    Route::middleware('feature.module:pages')->group(function () {
        Route::get('pages', [\App\Http\Controllers\Api\PublicPageController::class, 'index']);
        Route::get('pages/{slug}', [\App\Http\Controllers\Api\PublicPageController::class, 'show'])
            ->where('slug', '[a-zA-Z0-9][a-zA-Z0-9-]{0,190}');
    });
    Route::middleware('feature.module:forms')->group(function () {
        Route::get('forms/{slug}', [\App\Http\Controllers\Api\PublicFormController::class, 'show'])
            ->where('slug', '[a-zA-Z0-9][a-zA-Z0-9-]{0,190}');
        Route::post('forms/{slug}/submit', [\App\Http\Controllers\Api\PublicFormController::class, 'submit'])
            ->where('slug', '[a-zA-Z0-9][a-zA-Z0-9-]{0,190}')
            ->middleware('throttle:form-submit');
    });
    Route::get('site-content', [\App\Http\Controllers\Api\PublicSiteContentController::class, 'show']);
    /** Branding + site_languages + module toggles for marketing (no auth). */
    Route::get('site-meta', [\App\Http\Controllers\Api\SettingsController::class, 'publicMeta']);
    /** Layout shell: site-meta + primary menu + services (one round-trip for SSR). */
    Route::get('shell', [\App\Http\Controllers\Api\PublicShellController::class, 'show']);
    Route::middleware('feature.module:overlays')->group(function () {
        Route::get('overlays/{id}', [\App\Http\Controllers\Api\PublicOverlayController::class, 'show'])
            ->whereNumber('id');
    });
    /** Content-type singles without a dedicated website route (addon types); module gating lives in the registry. */
    Route::get('content-sitemap', [\App\Http\Controllers\Api\PublicContentController::class, 'sitemap']);
    Route::get('content/{prefix}/{slug}', [\App\Http\Controllers\Api\PublicContentController::class, 'show'])
        ->where('prefix', '[a-z0-9][a-z0-9-]{0,63}')
        ->where('slug', '[a-zA-Z0-9][a-zA-Z0-9-]{0,190}');
    /** Resolved nav tree for marketing header (locale query matches UI locale). */
    Route::get('menus/{slug}', [\App\Http\Controllers\Api\PublicMenuController::class, 'show'])
        ->where('slug', '[a-z0-9_-]{1,100}');
});

// Public preflight for media download (avoid auth blocking OPTIONS)
Route::options('/v1/media/{media}/download', function (\Illuminate\Http\Request $request, $media) {
    $origin = $request->headers->get('origin');
    $resp = response('', 204);
    if ($origin && CorsAllowedOrigin::isAllowed($origin)) {
        $resp->headers->set('Access-Control-Allow-Origin', $origin);
        $resp->headers->set('Access-Control-Allow-Credentials', 'true');
        $resp->headers->set('Access-Control-Allow-Headers', 'authorization, content-type, accept, origin, x-requested-with, range');
        $resp->headers->set('Access-Control-Allow-Methods', 'GET, OPTIONS');
        $resp->headers->set('Access-Control-Expose-Headers', 'Content-Disposition');
        $resp->headers->set('Cross-Origin-Resource-Policy', 'cross-origin');
        $resp->headers->set('Access-Control-Max-Age', (string) (int) config('cors.max_age', 0));
        $resp->headers->set('Vary', 'Origin');
    }

    return $resp;
})->where('media', '[0-9]+');

Route::middleware(['auth:sanctum', 'active.user'])->group(function () {
    Route::get('/me', [MeController::class, 'show']);
    Route::get('/me/addon-nav', [\App\Http\Controllers\Api\AddonNavController::class, 'index']);
    Route::patch('/me', [MeController::class, 'update']);
    Route::put('/me/password', [MeController::class, 'updatePassword'])->middleware('throttle:login');
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // Settings routes (outside v1 prefix to match frontend expectations)
    Route::get('/settings', [\App\Http\Controllers\Api\SettingsController::class, 'index'])->middleware('throttle:api');
    Route::put('/settings', [\App\Http\Controllers\Api\SettingsController::class, 'update'])->middleware('throttle:api');

    // Appearance builders (homepage, header, footer layout documents)
    Route::prefix('appearance')->middleware('throttle:api')->group(function () {
        Route::get('registries', [\App\Http\Controllers\Api\AppearanceController::class, 'registries']);
        Route::get('homepage', [\App\Http\Controllers\Api\AppearanceController::class, 'showHomepage']);
        Route::put('homepage', [\App\Http\Controllers\Api\AppearanceController::class, 'updateHomepage']);
        Route::get('header', [\App\Http\Controllers\Api\AppearanceController::class, 'showHeader']);
        Route::put('header', [\App\Http\Controllers\Api\AppearanceController::class, 'updateHeader']);
        Route::get('footer', [\App\Http\Controllers\Api\AppearanceController::class, 'showFooter']);
        Route::put('footer', [\App\Http\Controllers\Api\AppearanceController::class, 'updateFooter']);

        // Theme Builder layout listings: export/import + bulk actions (before `{kind}/{id}` routes).
        $chromeLayoutTransferRoutes = function (string $segment): void {
            $c = \App\Http\Controllers\Api\ChromeLayoutTransferController::class;
            Route::get($segment.'/export', [$c, 'export'])->defaults('kind', $segment);
            Route::post($segment.'/import', [$c, 'import'])->defaults('kind', $segment)->middleware('throttle:bulk');
            Route::post($segment.'/bulk-delete', [$c, 'bulkDelete'])->defaults('kind', $segment)->middleware('throttle:bulk');
            Route::post($segment.'/bulk-status', [$c, 'bulkStatus'])->defaults('kind', $segment)->middleware('throttle:bulk');
        };
        foreach (['headers', 'footers', 'bodies', 'singles', 'archives', 'loop-items'] as $segment) {
            $chromeLayoutTransferRoutes($segment);
        }
        Route::middleware('feature.module:overlays')->group(fn () => $chromeLayoutTransferRoutes('overlays'));

        Route::get('headers', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'indexHeaders']);
        Route::post('headers', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'storeHeader']);
        Route::get('headers/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'showHeader']);
        Route::put('headers/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'updateHeader']);
        Route::delete('headers/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'destroyHeader']);
        Route::post('headers/{id}/set-site-default', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'setSiteDefaultHeader']);

        Route::get('footers', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'indexFooters']);
        Route::post('footers', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'storeFooter']);
        Route::get('footers/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'showFooter']);
        Route::put('footers/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'updateFooter']);
        Route::delete('footers/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'destroyFooter']);
        Route::post('footers/{id}/set-site-default', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'setSiteDefaultFooter']);

        Route::get('bodies', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'indexBodies']);
        Route::post('bodies', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'storeBody']);
        Route::get('bodies/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'showBody']);
        Route::put('bodies/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'updateBody']);
        Route::delete('bodies/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'destroyBody']);

        Route::get('theme-templates', [\App\Http\Controllers\Api\ThemeTemplateController::class, 'index']);
        Route::post('theme-templates', [\App\Http\Controllers\Api\ThemeTemplateController::class, 'store']);
        Route::get('theme-templates/match', [\App\Http\Controllers\Api\ThemeTemplateController::class, 'match']);
        Route::get('theme-templates/{id}', [\App\Http\Controllers\Api\ThemeTemplateController::class, 'show']);
        Route::put('theme-templates/{id}', [\App\Http\Controllers\Api\ThemeTemplateController::class, 'update']);
        Route::delete('theme-templates/{id}', [\App\Http\Controllers\Api\ThemeTemplateController::class, 'destroy']);

        Route::get('chrome-type-defaults', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'showTypeDefaults']);
        Route::put('chrome-type-defaults', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'updateTypeDefaults']);

        Route::get('singles', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'indexSingles']);
        Route::post('singles', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'storeSingle']);
        Route::get('singles/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'showSingle']);
        Route::put('singles/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'updateSingle']);
        Route::delete('singles/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'destroySingle']);

        Route::get('archives', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'indexArchives']);
        Route::post('archives', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'storeArchive']);
        Route::get('archives/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'showArchive']);
        Route::put('archives/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'updateArchive']);
        Route::delete('archives/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'destroyArchive']);

        Route::get('loop-items', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'indexLoopItems']);
        Route::post('loop-items', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'storeLoopItem']);
        Route::get('loop-items/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'showLoopItem']);
        Route::put('loop-items/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'updateLoopItem']);
        Route::delete('loop-items/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'destroyLoopItem']);

        Route::middleware('feature.module:overlays')->group(function () {
            Route::get('overlays', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'indexOverlays']);
            Route::post('overlays', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'storeOverlay']);
            Route::get('overlays/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'showOverlay']);
            Route::put('overlays/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'updateOverlay']);
            Route::delete('overlays/{id}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'destroyOverlay']);
        });

        Route::get('globals', [\App\Http\Controllers\Api\BuilderGlobalController::class, 'index']);
        Route::post('globals', [\App\Http\Controllers\Api\BuilderGlobalController::class, 'store']);
        Route::get('globals/{id}', [\App\Http\Controllers\Api\BuilderGlobalController::class, 'show']);
        Route::put('globals/{id}', [\App\Http\Controllers\Api\BuilderGlobalController::class, 'update']);
        Route::delete('globals/{id}', [\App\Http\Controllers\Api\BuilderGlobalController::class, 'destroy']);

        Route::post('templates/bulk-delete', [\App\Http\Controllers\Api\BuilderTemplateController::class, 'bulkDelete'])->middleware('throttle:bulk');
        Route::get('templates', [\App\Http\Controllers\Api\BuilderTemplateController::class, 'index']);
        Route::post('templates', [\App\Http\Controllers\Api\BuilderTemplateController::class, 'store']);
        Route::get('templates/{id}', [\App\Http\Controllers\Api\BuilderTemplateController::class, 'show'])->whereNumber('id');
        Route::put('templates/{id}', [\App\Http\Controllers\Api\BuilderTemplateController::class, 'update'])->whereNumber('id');
        Route::delete('templates/{id}', [\App\Http\Controllers\Api\BuilderTemplateController::class, 'destroy'])->whereNumber('id');

        Route::get('design-kit', [\App\Http\Controllers\Api\DesignKitController::class, 'show']);
        Route::put('design-kit', [\App\Http\Controllers\Api\DesignKitController::class, 'update']);

        Route::get('link-search', \App\Http\Controllers\Api\BuilderLinkSearchController::class);
        Route::get('preview-records/{contentType}', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'previewRecords'])
            ->where('contentType', '[a-z_]+');
        Route::get('{kind}/{id}/preview-as', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'previewAs'])
            ->where('kind', 'headers|footers|bodies|singles|archives|loop-items|overlays');
        Route::post('{kind}/{id}/preview-as', [\App\Http\Controllers\Api\ChromeLayoutController::class, 'previewDraft'])
            ->where('kind', 'headers|footers|bodies|singles|archives|loop-items|overlays');
        Route::get('{kind}/{id}/revisions', [\App\Http\Controllers\Api\BuilderRevisionController::class, 'indexChrome'])
            ->where('kind', 'headers|footers|bodies|singles|archives|loop-items|overlays');
        Route::post('{kind}/{id}/revisions/{revisionId}/restore', [\App\Http\Controllers\Api\BuilderRevisionController::class, 'restoreChrome'])
            ->where('kind', 'headers|footers|bodies|singles|archives|loop-items|overlays');
        Route::get('globals/{id}/revisions', [\App\Http\Controllers\Api\BuilderRevisionController::class, 'indexGlobal']);
        Route::post('globals/{id}/revisions/{revisionId}/restore', [\App\Http\Controllers\Api\BuilderRevisionController::class, 'restoreGlobal']);
    });

    Route::prefix('v1')->name('v1.')->middleware('throttle:api')->group(function () {
        Route::post('content-slugs/suggest', [\App\Http\Controllers\Api\ContentSlugSuggestionController::class, 'suggest']);

        Route::middleware('feature.module:categories')->group(function () {
            Route::get('categories/export', [\App\Http\Controllers\Api\CategoryController::class, 'export']);
            Route::post('categories/import', [\App\Http\Controllers\Api\CategoryController::class, 'import'])->middleware('throttle:bulk');
            Route::post('categories/bulk-delete', [\App\Http\Controllers\Api\CategoryController::class, 'bulkDelete'])->middleware('throttle:bulk');
            Route::apiResource('categories', \App\Http\Controllers\Api\CategoryController::class);
        });

        Route::middleware('feature.module:skills')->group(function () {
            Route::get('skills/export', [\App\Http\Controllers\Api\SkillController::class, 'export']);
            Route::post('skills/import', [\App\Http\Controllers\Api\SkillController::class, 'import'])->middleware('throttle:bulk');
            Route::post('skills/bulk-delete', [\App\Http\Controllers\Api\SkillController::class, 'bulkDelete'])->middleware('throttle:bulk');
            Route::apiResource('skills', \App\Http\Controllers\Api\SkillController::class);
        });

        Route::middleware('feature.module:services')->group(function () {
            Route::get('services/export', [\App\Http\Controllers\Api\ServiceController::class, 'export']);
            Route::post('services/import', [\App\Http\Controllers\Api\ServiceController::class, 'import'])->middleware('throttle:bulk');
            Route::post('services/bulk-delete', [\App\Http\Controllers\Api\ServiceController::class, 'bulkDelete'])->middleware('throttle:bulk');
            Route::apiResource('services', \App\Http\Controllers\Api\ServiceController::class);
        });

        Route::middleware('feature.module:testimonials')->group(function () {
            Route::get('testimonials/export', [\App\Http\Controllers\Api\TestimonialController::class, 'export']);
            Route::post('testimonials/import', [\App\Http\Controllers\Api\TestimonialController::class, 'import'])->middleware('throttle:bulk');
            Route::post('testimonials/bulk-delete', [\App\Http\Controllers\Api\TestimonialController::class, 'bulkDelete'])->middleware('throttle:bulk');
            Route::post('testimonials/bulk-approval', [\App\Http\Controllers\Api\TestimonialController::class, 'bulkApproval'])->middleware('throttle:bulk');
            Route::apiResource('testimonials', \App\Http\Controllers\Api\TestimonialController::class);
        });

        Route::middleware('feature.module:projects')->group(function () {
            Route::get('projects/export', [\App\Http\Controllers\Api\ProjectController::class, 'export']);
            Route::post('projects/import', [\App\Http\Controllers\Api\ProjectController::class, 'import'])->middleware('throttle:bulk');
            Route::post('projects/bulk-delete', [\App\Http\Controllers\Api\ProjectController::class, 'bulkDelete'])->middleware('throttle:bulk');
            Route::apiResource('projects', \App\Http\Controllers\Api\ProjectController::class);
        });

        Route::middleware('feature.module:blog')->group(function () {
            Route::get('blog-posts/export', [\App\Http\Controllers\Api\BlogPostController::class, 'export']);
            Route::post('blog-posts/import', [\App\Http\Controllers\Api\BlogPostController::class, 'import'])->middleware('throttle:bulk');
            Route::get('blog-posts/{blogPost}/revisions', [\App\Http\Controllers\Api\BuilderRevisionController::class, 'indexBlogPost']);
            Route::post('blog-posts/{blogPost}/revisions/{revisionId}/restore', [\App\Http\Controllers\Api\BuilderRevisionController::class, 'restoreBlogPost']);
            Route::apiResource('blog-posts', \App\Http\Controllers\Api\BlogPostController::class);
        });

        Route::middleware('feature.module:pages')->group(function () {
            Route::get('pages/export', [\App\Http\Controllers\Api\PageController::class, 'export']);
            Route::post('pages/import', [\App\Http\Controllers\Api\PageController::class, 'import'])->middleware('throttle:bulk');
            Route::post('pages/bulk-delete', [\App\Http\Controllers\Api\PageController::class, 'bulkDelete'])->middleware('throttle:bulk');
            Route::get('pages/{page}/revisions', [\App\Http\Controllers\Api\BuilderRevisionController::class, 'indexPage']);
            Route::post('pages/{page}/revisions/{revisionId}/restore', [\App\Http\Controllers\Api\BuilderRevisionController::class, 'restorePage']);
            Route::apiResource('pages', \App\Http\Controllers\Api\PageController::class);
        });

        Route::middleware('feature.module:forms')->group(function () {
            Route::post('forms/bulk-delete', [\App\Http\Controllers\Api\FormController::class, 'bulkDelete'])->middleware('throttle:bulk');
            Route::get('forms/{form}/submissions/export', [\App\Http\Controllers\Api\FormSubmissionController::class, 'exportCsv']);
            Route::post('forms/{form}/submissions/bulk-update', [\App\Http\Controllers\Api\FormSubmissionController::class, 'bulkUpdate'])->middleware('throttle:bulk');
            Route::get('forms/{form}/submissions', [\App\Http\Controllers\Api\FormSubmissionController::class, 'index']);
            Route::get('forms/{form}/submissions/{submission}', [\App\Http\Controllers\Api\FormSubmissionController::class, 'show']);
            Route::patch('forms/{form}/submissions/{submission}', [\App\Http\Controllers\Api\FormSubmissionController::class, 'update']);
            Route::delete('forms/{form}/submissions/{submission}', [\App\Http\Controllers\Api\FormSubmissionController::class, 'destroy']);
            Route::get('forms/{form}/revisions', [\App\Http\Controllers\Api\BuilderRevisionController::class, 'indexForm']);
            Route::post('forms/{form}/revisions/{revisionId}/restore', [\App\Http\Controllers\Api\BuilderRevisionController::class, 'restoreForm']);
            Route::apiResource('forms', \App\Http\Controllers\Api\FormController::class);
        });

        Route::middleware('feature.module:users')->group(function () {
            Route::post('users/bulk-delete', [\App\Http\Controllers\Api\UserController::class, 'bulkDelete'])->middleware('throttle:bulk');
            Route::post('users/bulk-status', [\App\Http\Controllers\Api\UserController::class, 'bulkStatus'])->middleware('throttle:bulk');
            Route::apiResource('users', \App\Http\Controllers\Api\UserController::class);
            Route::get('roles', [\App\Http\Controllers\Api\RoleController::class, 'index']);
        });

        Route::get('cache/status', [\App\Http\Controllers\Api\CacheController::class, 'status']);
        Route::post('cache/clear', [\App\Http\Controllers\Api\CacheController::class, 'clear']);

        Route::get('system/health', [\App\Http\Controllers\Api\SystemHealthController::class, 'show']);
        Route::get('system/backups', [\App\Http\Controllers\Api\DatabaseBackupController::class, 'index']);
        Route::post('system/backups', [\App\Http\Controllers\Api\DatabaseBackupController::class, 'store'])->middleware('throttle:bulk');
        Route::post('system/backups/restore', [\App\Http\Controllers\Api\DatabaseBackupController::class, 'restore'])
            ->middleware(['large.uploads', 'throttle:bulk']);
        Route::get('system/backups/{filename}', [\App\Http\Controllers\Api\DatabaseBackupController::class, 'download'])
            ->where('filename', '[A-Za-z0-9][A-Za-z0-9._-]{0,180}\\.sql');
        Route::delete('system/backups/{filename}', [\App\Http\Controllers\Api\DatabaseBackupController::class, 'destroy'])
            ->where('filename', '[A-Za-z0-9][A-Za-z0-9._-]{0,180}\\.sql');

        Route::get('system/search-replace/tables', [\App\Http\Controllers\Api\SearchReplaceController::class, 'tables']);
        Route::post('system/search-replace/preview', [\App\Http\Controllers\Api\SearchReplaceController::class, 'preview'])
            ->middleware('throttle:bulk');
        Route::post('system/search-replace/apply', [\App\Http\Controllers\Api\SearchReplaceController::class, 'apply'])
            ->middleware('throttle:bulk');

        Route::get('activity', [\App\Http\Controllers\Api\ActivityController::class, 'index']);
        Route::get('activity/export', [\App\Http\Controllers\Api\ActivityController::class, 'export'])->middleware('throttle:bulk');
        Route::get('dashboard/metrics', [\App\Http\Controllers\Api\DashboardMetricsController::class, 'index']);

        Route::prefix('notifications')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\NotificationController::class, 'index']);
            Route::post('{id}/read', [\App\Http\Controllers\Api\NotificationController::class, 'markRead']);
            Route::post('{id}/unread', [\App\Http\Controllers\Api\NotificationController::class, 'markUnread']);
            Route::delete('{id}', [\App\Http\Controllers\Api\NotificationController::class, 'destroy']);
        });

        Route::middleware('feature.module:media')->group(function () {
            Route::prefix('media')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\MediaController::class, 'index']);
                Route::get('/statistics', [\App\Http\Controllers\Api\MediaController::class, 'statistics']);
                Route::get('/lookup', [\App\Http\Controllers\Api\MediaController::class, 'lookup']);
                Route::get('/{media}', [\App\Http\Controllers\Api\MediaController::class, 'show'])->where('media', '[0-9]+');
                Route::get('/{media}/download-link', [\App\Http\Controllers\Api\MediaController::class, 'downloadLink'])->where('media', '[0-9]+');
                Route::get('/{media}/download', [\App\Http\Controllers\Api\MediaController::class, 'download'])->where('media', '[0-9]+');
                Route::post('/upload', [\App\Http\Controllers\Api\MediaController::class, 'upload'])->middleware(['large.uploads', 'throttle:uploads']);
                Route::put('/{media}', [\App\Http\Controllers\Api\MediaController::class, 'update'])->where('media', '[0-9]+');
                Route::put('/{media}/framing', [\App\Http\Controllers\Api\MediaController::class, 'updateFraming'])->where('media', '[0-9]+');
                Route::delete('/{media}', [\App\Http\Controllers\Api\MediaController::class, 'destroy'])->where('media', '[0-9]+');
                Route::post('/bulk-delete', [\App\Http\Controllers\Api\MediaController::class, 'bulkDelete'])->middleware('throttle:bulk');
                Route::get('/bulk-download', [\App\Http\Controllers\Api\MediaController::class, 'bulkDownload'])
                    ->middleware('throttle:bulk');
                Route::post('/move-to-folder', [\App\Http\Controllers\Api\MediaController::class, 'moveToFolder']);
                Route::get('/folders/list', [\App\Http\Controllers\Api\MediaController::class, 'getFolders']);
                Route::post('/folders', [\App\Http\Controllers\Api\MediaController::class, 'createFolder']);
                Route::put('/folders/{folder}', [\App\Http\Controllers\Api\MediaController::class, 'updateFolder']);
                Route::delete('/folders/{folder}', [\App\Http\Controllers\Api\MediaController::class, 'deleteFolder']);
            });
            Route::post('media/{type}/{id}/{collection}', [\App\Http\Controllers\Api\MediaController::class, 'store'])->middleware('throttle:uploads');
        });

        Route::middleware('feature.module:seo')->group(function () {
            Route::put('seo/{type}/{id}', [\App\Http\Controllers\Api\SeoMetaController::class, 'update']);
        });

        Route::middleware('feature.module:promotion')->prefix('promotion')->group(function () {
            Route::get('audit', [\App\Http\Controllers\Api\Promotion\PromotionController::class, 'audit']);
            Route::post('seo/apply', [\App\Http\Controllers\Api\Promotion\PromotionController::class, 'applySeo']);
            Route::post('drafts', [\App\Http\Controllers\Api\Promotion\PromotionController::class, 'upsertDraft']);
            Route::get('proposals', [\App\Http\Controllers\Api\Promotion\PromotionController::class, 'listProposals']);
            Route::post('proposals', [\App\Http\Controllers\Api\Promotion\PromotionController::class, 'storeProposal']);
            Route::post('proposals/{proposal}/approve', [\App\Http\Controllers\Api\Promotion\PromotionController::class, 'approveProposal']);
            Route::post('proposals/{proposal}/apply', [\App\Http\Controllers\Api\Promotion\PromotionController::class, 'applyProposal']);
            Route::get('insights', [\App\Http\Controllers\Api\Promotion\PromotionController::class, 'insights']);
        });

        Route::get('fonts', [\App\Http\Controllers\Api\FontController::class, 'index']);
        Route::post('fonts', [\App\Http\Controllers\Api\FontController::class, 'store']);
        Route::post('fonts/upload', [\App\Http\Controllers\Api\FontController::class, 'upload'])->middleware('throttle:uploads');
        Route::get('fonts/{font}', [\App\Http\Controllers\Api\FontController::class, 'show'])->where('font', '[0-9]+');
        Route::put('fonts/{font}', [\App\Http\Controllers\Api\FontController::class, 'update'])->where('font', '[0-9]+');
        Route::delete('fonts/{font}', [\App\Http\Controllers\Api\FontController::class, 'destroy'])->where('font', '[0-9]+');

        Route::get('menus', [\App\Http\Controllers\Api\MenuController::class, 'index']);
        Route::post('menus', [\App\Http\Controllers\Api\MenuController::class, 'store']);
        Route::get('menus/{menu}', [\App\Http\Controllers\Api\MenuController::class, 'show']);
        Route::put('menus/{menu}', [\App\Http\Controllers\Api\MenuController::class, 'update']);
        Route::delete('menus/{menu}', [\App\Http\Controllers\Api\MenuController::class, 'destroy']);
        Route::post('menus/{menu}/items', [\App\Http\Controllers\Api\MenuItemController::class, 'store']);
        Route::put('menus/{menu}/items/reorder', [\App\Http\Controllers\Api\MenuItemController::class, 'reorder']);
        Route::put('menu-items/{menu_item}', [\App\Http\Controllers\Api\MenuItemController::class, 'update']);
        Route::delete('menu-items/{menu_item}', [\App\Http\Controllers\Api\MenuItemController::class, 'destroy']);
    });
});
