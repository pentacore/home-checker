<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Rules\PersonalRules;
use App\Http\Rules\UsableCategory;
use App\Money\Money;
use App\Personal\PersonalMonthLine;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdatePersonalMonthLineRequest extends FormRequest
{
    use ReadsCategory;

    /**
     * Only the fields that were sent, as the month editor takes them.
     *
     * @return array{actual?: Money|null, note?: string|null, category_id?: int|null}
     */
    public function changes(): array
    {
        $changes = [];

        if ($this->has('actual_minor')) {
            $changes['actual'] = $this->input('actual_minor') === null
                ? null
                : Money::of($this->integer('actual_minor'), $this->string('actual_currency')->toString());
        }

        if ($this->has('note')) {
            $changes['note'] = $this->filled('note') ? $this->string('note')->toString() : null;
        }

        if ($this->has('category_id')) {
            $changes['category_id'] = $this->categoryId();
        }

        return $changes;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** What was really paid, in minor units of `actual_currency`. Null takes it away, so that the planned amount counts again. Left out, it stays as it is. */
            'actual_minor' => ['sometimes', 'nullable', ...PersonalRules::amount()],
            /** The currency of `actual_minor`, required with it: that of the line, or the household's base currency as on the bank statement, which needs no exchange rate. On the line of a debt only the debt's. */
            'actual_currency' => [Rule::prohibitedIf($this->input('actual_minor') === null), 'required_with:actual_minor', 'nullable', ...PersonalRules::currency()],
            /** The caller's own note on the line, for this month only. Null takes it away. Left out, it stays as it is. */
            'note' => ['sometimes', ...PersonalRules::comment()],
            /** What the money goes to, one of the household's categories that is not removed, or the one it has; null takes it away. Only for a line that was added to the month by itself: any other has that of its payment or debt. Sent alone, it can be changed in a closed month too. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), $this->currentCategoryId())],
        ];
    }

    /**
     * The category the line has now. Not in `rules()`, where Typefinder warns of the branch
     * (https://github.com/pentacore/Laravel-Typefinder/issues/426).
     */
    private function currentCategoryId(): ?int
    {
        $personalLine = $this->route('personalLine');

        return $personalLine instanceof PersonalMonthLine ? $personalLine->category_id : null;
    }
}
