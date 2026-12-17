<?php

declare(strict_types=1);

use App\Households\Household;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Inserts a token the way it was stored before the morph map: typed with the class name.
 */
function legacyToken(User $user): int
{
    return DB::table('personal_access_tokens')->insertGetId([
        'tokenable_type' => User::class,
        'tokenable_id' => $user->id,
        'name' => 'legacy',
        'token' => hash('sha256', 'legacy-token'),
        'abilities' => '["read"]',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function userMorphMigration(): Migration
{
    return require database_path('migrations/2026_12_17_100100_rewrite_user_morph_type_for_audit_morph_map.php');
}

beforeEach(function (): void {
    $this->user = User::factory()->inHousehold(Household::factory()->create())->create();
});

it('migrates a token typed with the class name so it shows in the users tokens', function (): void {
    $id = legacyToken($this->user);
    $current = $this->user->createToken('current', ['read'])->accessToken;

    expect($this->user->tokens()->pluck('id')->all())->toBe([$current->id]);

    userMorphMigration()->up();

    expect($this->user->tokens()->pluck('id')->sort()->values()->all())->toBe([$id, $current->id])
        ->and(DB::table('personal_access_tokens')->where('id', $id)->value('tokenable_type'))->toBe('user');
});

it('puts the class name back when rolled back', function (): void {
    $id = $this->user->createToken('current', ['read'])->accessToken->id;

    userMorphMigration()->down();

    expect(DB::table('personal_access_tokens')->where('id', $id)->value('tokenable_type'))->toBe(User::class);
});
