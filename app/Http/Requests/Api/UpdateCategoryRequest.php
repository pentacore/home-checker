<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Categories\Category;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateCategoryRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The new name of the category, unique in the household whatever its case, the removed ones included. */
            'name' => ['sometimes', 'required', 'string', 'max:'.Category::NAME_MAX_LENGTH],
            /** The place of the category among those that can be chosen, 1 being the first; past the end is last. A removed category has none. */
            'position' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.Category::LIMIT],
            /** True takes the category out of what can be chosen, and what has it keeps it. False brings it back, last in the list unless `position` says otherwise. */
            'removed' => ['sometimes', 'required', 'boolean'],
        ];
    }
}
