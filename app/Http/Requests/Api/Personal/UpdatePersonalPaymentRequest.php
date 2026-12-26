<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Http\Rules\UsableCategory;
use App\Personal\PersonalPayment;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class UpdatePersonalPaymentRequest extends FormRequest
{
    use ReadsCategory;

    /**
     * Only the fields that were sent, as the payment editor takes them.
     *
     * @return array{name?: string, comment?: string|null, shared?: bool, last_month?: CarbonImmutable|null, category_id?: int|null}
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

        if ($this->has('last_month')) {
            $changes['last_month'] = $this->filled('last_month') ? MonthKey::parse($this->string('last_month')->toString()) : null;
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
            /** The new name. */
            'name' => ['sometimes', 'required', ...PersonalRules::name()],
            /** The comment; null takes it away. */
            'comment' => ['sometimes', ...PersonalRules::comment()],
            /** Whether those the caller shares picked payments with see this one; refused as true for money in. Send it only to change it. */
            'shared' => ['sometimes', 'required', 'boolean'],
            /** The last month a payment can fall due, as `YYYY-MM`, not before the first; null takes the end away. */
            'last_month' => ['sometimes', 'nullable', ...PersonalRules::month()],
            /** What the money goes to, one of the household's categories that is not removed, or the one it has; null takes it away. It counts for every month, closed ones too. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), $this->currentCategoryId())],
        ];
    }

    /**
     * The category the payment has now. Not in `rules()`, where Typefinder warns of the branch
     * (https://github.com/pentacore/Laravel-Typefinder/issues/426).
     */
    private function currentCategoryId(): ?int
    {
        $payment = $this->route('payment');

        return $payment instanceof PersonalPayment ? $payment->category_id : null;
    }
}
