<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use App\Households\MemberRole;
use App\Http\Middleware\SetLocale;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Override;

/**
 * A member's name and language, what they sign in with and as what: the whole form, saved in one go.
 */
final class UpdateMemberAccountRequest extends FormRequest
{
    use ProfileValidationRules;

    #[Override]
    protected $redirectRoute = 'member-settings.index';

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $member = $this->route('member');

        return [
            ...$this->profileRules($member instanceof User ? $member : null),
            'locale' => ['required', 'string', Rule::in(SetLocale::SUPPORTED)],
            'role' => ['required', Rule::enum(MemberRole::class)],
        ];
    }
}
