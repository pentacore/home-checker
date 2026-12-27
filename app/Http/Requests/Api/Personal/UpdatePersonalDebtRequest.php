<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Http\Rules\UsableCategory;
use App\Personal\Debts\PersonalDebt;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class UpdatePersonalDebtRequest extends FormRequest
{
    use ReadsCategory;

    /**
     * Only the fields that were sent, as the debt editor takes them.
     *
     * @return array{name?: string, comment?: string|null, shared?: bool, ended_from?: CarbonImmutable|null, category_id?: int|null, is_new?: bool}
     */
    public function changes(): array
    {
        $changes = [];

        if ($this->has('name')) {
            $changes['name'] = $this->string('name')->toString();
        }

        if ($this->has('comment')) {
            $changes['comment'] = $this->filled('comment') ? $this->string('comment')->toString() : null;
        }

        if ($this->has('shared')) {
            $changes['shared'] = $this->boolean('shared');
        }

        if ($this->has('ended_from')) {
            $changes['ended_from'] = $this->filled('ended_from') ? MonthKey::parse($this->string('ended_from')->toString()) : null;
        }

        if ($this->has('category_id')) {
            $changes['category_id'] = $this->categoryId();
        }

        if ($this->has('is_new')) {
            $changes['is_new'] = $this->boolean('is_new');
        }

        return $changes;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The new name. */
            'name' => ['sometimes', 'required', ...PersonalRules::name()],
            /** The comment; null takes it away. */
            'comment' => ['sometimes', ...PersonalRules::comment()],
            /** Whether those the caller shares picked payments with see the payment of this debt, without the balance: the last payment is what was left, and with straight amortisation the amounts tell roughly what is owed. Refused as true for a card. Send it only to change it. */
            'shared' => ['sometimes', 'required', 'boolean'],
            /** For a card only: the first month it is no longer used, as `YYYY-MM`, when nothing is owed on it by then; null takes the card up again. Refused, null too, for a debt that has moved into another: undo the move first. */
            'ended_from' => ['sometimes', 'nullable', ...PersonalRules::month()],
            /** What the payments go to, one of the household's categories that is not removed, or the one it has; null takes it away. It counts for every month, closed ones too. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), $this->currentCategoryId())],
            /** Whether the debt was taken in its first month, and not only followed from then. Only its history goes by it, so it can be changed whatever is closed. Refused as true while the debt has older balances, and for a collected debt, whose loans tell it each. */
            'is_new' => ['sometimes', 'required', 'boolean'],
        ];
    }

    /**
     * The category the debt has now. Not in `rules()`, where Typefinder warns of the branch
     * (https://github.com/pentacore/Laravel-Typefinder/issues/426).
     */
    private function currentCategoryId(): ?int
    {
        $debt = $this->route('debt');

        return $debt instanceof PersonalDebt ? $debt->category_id : null;
    }
}
