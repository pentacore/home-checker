<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Costs\MonthKey;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Override;

final class DeactivateMemberRequest extends FormRequest
{
    #[Override]
    protected $redirectRoute = 'member-settings.index';

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // The last month they contribute to, as `YYYY-MM`.
            'last_month' => ['required', 'string', 'regex:'.MonthKey::PATTERN],
        ];
    }
}
