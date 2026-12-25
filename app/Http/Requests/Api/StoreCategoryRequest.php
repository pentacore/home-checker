<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Categories\Category;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StoreCategoryRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The name of the category, unique in the household whatever its case. The name of a removed category brings that one back. */
            'name' => ['required', 'string', 'max:'.Category::NAME_MAX_LENGTH],
        ];
    }
}
