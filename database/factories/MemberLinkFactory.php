<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Households\MemberLink;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Override;

/**
 * @extends Factory<MemberLink>
 */
class MemberLinkFactory extends Factory
{
    #[Override]
    protected $model = MemberLink::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'token_hash' => MemberLink::hash(Str::random(64)),
            'created_by' => null,
            'expires_at' => now()->addDays(7),
        ];
    }
}
