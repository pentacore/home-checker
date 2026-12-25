<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Costs\MonthStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A month in the list of someone's months, without its figures.
 *
 * @property array{month: CarbonImmutable, status: MonthStatus} $resource
 */
final class PersonalMonthSummaryResource extends JsonResource
{
    /**
     * @return array{month: string, status: 'planned'|'open'|'closed'}
     */
    public function toArray(Request $request): array
    {
        return [
            /** The month as `YYYY-MM`. */
            'month' => MonthKey::format($this->resource['month']),
            /** `open` while it can be corrected, `closed` when it is frozen, `planned` for one that is not opened yet and can be. */
            'status' => $this->resource['status']->value,
        ];
    }
}
