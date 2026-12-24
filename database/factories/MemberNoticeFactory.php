<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Households\MemberEvent;
use App\Households\MemberNotice;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Override;

/**
 * @extends Factory<MemberNotice>
 */
class MemberNoticeFactory extends Factory
{
    #[Override]
    protected $model = MemberNotice::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'by_user_id' => null,
            'kind' => MemberEvent::AccountChanged,
        ];
    }
}
