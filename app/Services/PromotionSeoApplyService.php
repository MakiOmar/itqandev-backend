<?php

namespace App\Services;

use App\Models\SeoMeta;
use App\Support\FeatureModules;
use App\Support\SiteLanguages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PromotionSeoApplyService
{
    public function __construct(
        protected ModelResolverService $modelResolver,
    ) {}

    /**
     * Empty-only SEO fill. Returns applied fields, skipped (non-empty), or approval_required.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function apply(Request $request, string $type, int $id, string $locale, array $fields, bool $dryRun = false): array
    {
        if (! FeatureModules::enabled('seo')) {
            abort(403, 'SEO module disabled.');
        }

        $enabledLocales = array_values(array_map(
            static fn (array $row) => $row['code'],
            SiteLanguages::all()
        ));

        $locale = strtolower(trim($locale));
        Validator::make(
            ['locale' => $locale],
            ['locale' => ['required', 'string', 'max:16', Rule::in($enabledLocales)]]
        )->validate();

        $allowed = [
            'meta_title',
            'meta_description',
            'og_title',
            'og_description',
            'og_image',
            'twitter_card',
        ];

        $incoming = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $fields) && is_string($fields[$key]) && trim($fields[$key]) !== '') {
                $incoming[$key] = trim($fields[$key]);
            }
        }

        if (array_key_exists('canonical_url', $fields) && filled($fields['canonical_url'])) {
            return [
                'status' => 'approval_required',
                'reason' => 'canonical_url',
                'message' => 'Setting canonical_url requires a promotion proposal.',
            ];
        }
        if (array_key_exists('schema', $fields) && $fields['schema'] !== null && $fields['schema'] !== '') {
            return [
                'status' => 'approval_required',
                'reason' => 'schema',
                'message' => 'Writing schema requires a promotion proposal.',
            ];
        }

        if ($incoming === []) {
            throw ValidationException::withMessages(['fields' => 'No applyable SEO fields provided.']);
        }

        if (isset($incoming['og_image']) && ! preg_match('#^https://#i', $incoming['og_image'])) {
            throw ValidationException::withMessages(['og_image' => 'og_image must be an absolute https URL.']);
        }

        $model = $this->modelResolver->resolveModel($type, $id);
        /** @var SeoMeta|null $meta */
        $meta = $model->seoMetas()->where('locale', $locale)->first();

        $toWrite = [];
        $skipped = [];
        foreach ($incoming as $key => $value) {
            $existing = $meta?->{$key};
            if (is_string($existing) && trim($existing) !== '') {
                $skipped[$key] = 'non_empty';
                continue;
            }
            $toWrite[$key] = $value;
        }

        if ($toWrite === [] && $skipped !== []) {
            return [
                'status' => 'approval_required',
                'reason' => 'overwrite',
                'message' => 'All provided fields already have values; overwrite requires a proposal.',
                'skipped' => $skipped,
            ];
        }

        if ($dryRun) {
            return [
                'status' => 'dry_run',
                'would_write' => $toWrite,
                'skipped' => $skipped,
                'locale' => $locale,
                'type' => $type,
                'id' => $id,
            ];
        }

        $meta = $model->seoMetas()->updateOrCreate(
            ['locale' => $locale],
            array_merge($toWrite, ['locale' => $locale])
        );

        ActivityLogService::record('promotion.seo_applied', $meta, [
            'type' => $type,
            'id' => $id,
            'locale' => $locale,
            'written' => array_keys($toWrite),
            'skipped' => $skipped,
        ], $request);

        return [
            'status' => 'applied',
            'written' => $toWrite,
            'skipped' => $skipped,
            'meta' => $meta,
        ];
    }
}
