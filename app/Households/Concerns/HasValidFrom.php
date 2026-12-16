<?php

declare(strict_types=1);

namespace App\Households\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * For a model whose rows are versions of a value for an owner, each in force from its
 * `valid_from` date: a change adds a row and never edits an old one.
 *
 * @mixin Model
 */
trait HasValidFrom
{
    /**
     * Keep, per owner, the one version in force on $date: the row with the greatest
     * `valid_from` that is not after it. Owners with no such row drop out.
     *
     * @param  Builder<static>  $query
     */
    protected function scopeEffectiveOn(Builder $query, CarbonInterface $date): void
    {
        $table = $this->getTable();
        $owner = $this->validFromOwnerColumn();

        $query->where($table.'.valid_from', '=', function (QueryBuilder $latest) use ($table, $owner, $date): void {
            $latest->from($table, 'latest')
                ->selectRaw('max(latest.valid_from)')
                ->whereColumn('latest.'.$owner, $table.'.'.$owner)
                ->where('latest.valid_from', '<=', $date->toDateString());
        });
    }

    /**
     * The column naming the owner whose versions these are.
     */
    protected function validFromOwnerColumn(): string
    {
        return 'user_id';
    }
}
