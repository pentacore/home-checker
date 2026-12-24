<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Who takes part in a household's months. The members and every contribution of theirs are read once, so that asking
 * about many months costs no more queries than asking about one.
 */
final readonly class HouseholdParticipants
{
    /**
     * @param  Collection<int, User>  $members  By id, each with `contributions` loaded.
     */
    private function __construct(
        private Household $household,
        private Collection $members,
    ) {}

    public static function for(Household $household): self
    {
        return new self($household, $household->members()->with('contributions')->orderBy('id')->get()->toBase());
    }

    /**
     * Who pays the household's bills now.
     *
     * @throws MonthCannotBePlanned when the household has no payer among its members
     */
    public function payer(): User
    {
        $payer = $this->members->firstWhere('id', $this->household->payer_id);

        return $payer instanceof User ? $payer : throw MonthCannotBePlanned::noPayer();
    }

    /**
     * The people of the month a date is in, by the contribution each had in force on its first day. The payer's own
     * contribution is ignored, and `none` or no contribution means not taking part. Deactivation is not looked at: it
     * writes a `none` contribution.
     *
     * @param  User|null  $payer  Who paid then; the household's payer when not given.
     *
     * @throws MonthCannotBePlanned when no payer is given and the household has none among its members
     */
    public function inMonth(CarbonImmutable $month, ?User $payer = null): MonthParties
    {
        $payer ??= $this->payer();
        $first = $month->startOfMonth()->toDateString();
        $others = [];
        $participants = [];

        foreach ($this->members as $member) {
            if ($member->id === $payer->id) {
                continue;
            }

            $contribution = $member->contributions
                ->filter(fn (MemberContribution $version): bool => $version->valid_from->toDateString() <= $first)
                ->sortByDesc('valid_from')
                ->first();

            if (! $contribution instanceof MemberContribution || $contribution->kind === ContributionKind::None) {
                continue;
            }

            $others[] = $member;
            $participants[] = new Participant(
                $member->id,
                $contribution->kind,
                $contribution->amount_minor === null ? null : Money::of($contribution->amount_minor, $contribution->currency),
            );
        }

        return MonthParties::of($payer, $others, $participants);
    }
}
