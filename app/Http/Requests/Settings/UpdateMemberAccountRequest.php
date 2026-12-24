<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use App\Households\MemberRole;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Override;

/**
 * What a member signs in with and as what. The name and the language are saved through the API.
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
            'email' => $this->emailRules($member instanceof User ? $member : null),
            'role' => ['required', Rule::enum(MemberRole::class)],
        ];
    }
}
