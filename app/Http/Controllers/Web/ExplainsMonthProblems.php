<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Currency\RateUnavailable;
use App\Households\Household;
use App\Models\User;
use Closure;

/**
 * What the month pages share: a month that cannot be shown says why on the page, in the member's language, the same
 * message the API answers with, instead of failing the page; and the household's members by name.
 */
trait ExplainsMonthProblems
{
    /**
     * Runs `$show` and returns its result with no problem, or null with the reason the household's month cannot be
     * planned or converted now.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $show
     * @return array{0: TResult|null, 1: string|null}
     */
    private function explained(Closure $show): array
    {
        try {
            return [$show(), null];
        } catch (MonthCannotBePlanned $exception) {
            return [null, $exception->getMessage()];
        } catch (RateUnavailable $exception) {
            return [null, __('No exchange rate from :from to :to is available right now. Try again later.', [
                'from' => $exception->from ?? '?',
                'to' => $exception->to ?? '?',
            ])];
        }
    }

    /**
     * Everyone in the household by id, also those who are no longer active, so a page can name the people of any month.
     *
     * @return list<array{id: int, name: string}>
     */
    private function membersOf(?Household $household): array
    {
        if (! $household instanceof Household) {
            return [];
        }

        return array_values($household->members()->orderBy('id')->get()
            ->map(fn (User $member): array => ['id' => $member->id, 'name' => $member->name])
            ->all());
    }
}
