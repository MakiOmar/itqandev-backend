<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Published rows with a future published_at stay off public surfaces until that time.
 */
trait HasPublicPublishSchedule
{
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query
            ->where($query->getModel()->getTable().'.status', 'published')
            ->where(function (Builder $inner) {
                $column = $inner->getModel()->getTable().'.published_at';
                $inner->whereNull($column)->orWhere($column, '<=', now());
            });
    }

    public function isPubliclyVisible(): bool
    {
        if (($this->status ?? null) !== 'published') {
            return false;
        }

        $at = $this->published_at;
        if ($at === null) {
            return true;
        }

        return $at->lte(now());
    }
}
