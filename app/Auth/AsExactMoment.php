<?php

declare(strict_types=1);

namespace App\Auth;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Pentacore\Typefinder\Attributes\TypefinderCast;

/**
 * An instant to the microsecond in a `timestamptz(6)` column, written with its offset. The ordinary `datetime` cast drops
 * the fraction, and the offset too, which leaves the hour that comes twice in autumn ambiguous: not good enough for a
 * comparison that decides who stays signed in.
 *
 * @implements CastsAttributes<CarbonImmutable, CarbonInterface>
 */
#[TypefinderCast('string')]
final class AsExactMoment implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return is_string($value) ? CarbonImmutable::parse($value) : null;
    }

    /**
     * @param  CarbonInterface|null  $value
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value?->format('Y-m-d H:i:s.uP');
    }
}
