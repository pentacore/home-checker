<?php

declare(strict_types=1);

use App\Households\Household;
use App\Households\MemberManager;
use App\Models\User;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Support\Facades\DB;
use Tests\Support\PersonalHome;

require_once __DIR__.'/../../Support/leaks.php';

beforeEach(fn () => prepareLeaks($this));

it('gives nothing personal to a token without the ability for it', function (array $abilities): void {
    ledgerOfSam($this->household, $this->alex, $this->sam, $this->kim);
    $walk = $this->walk->withAbilities($abilities)->withTokensOf($this->sam, $this->alex);
    // The pages go by the session, and not by the token.
    $read = fn (User $caller, array $ids): array => array_values(array_filter(
        [...$walk->with($ids)->reads($caller), ...$walk->with($ids)->writes($caller)],
        fn (array $answer): bool => in_array($answer['by'], ['api', 'mcp'], true),
    ));

    DB::beginTransaction();
    sharePicked($this->sam);
    $ids = [...keepToOneself($this->sam), ...spendAlone($this->sam)];
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);
    $secrets = [...PICKED, PICKED_SUM, ...UNPICKED, ...historySecrets($this->sam), ...NEVER_SHOWN, ...OWN_ONLY, ...SPENT, SPENT_WITH_DINNER, SPENT_ALONE, ...$ids['expense'], ...personalIds($this->sam), ...$this->sam->personalPays()->pluck('id')->all()];
    $with = [$read($this->sam, $ids), $read($this->alex, $ids)];
    DB::rollBack();

    // Neither of one's own page, nor of one that is shared, nor by any difference that there is one.
    foreach ([$this->sam, $this->alex] as $index => $caller) {
        $answers = $with[$index];
        expect(differences(bodies($read($caller, $ids)), bodies($answers)))->toBe([]);
        $personal = array_filter($answers, fn (array $answer): bool => str_starts_with($answer['route'], 'personal-'));

        expect(leaks($answers, $secrets))->toBe([])
            ->and(count($personal))->toBeGreaterThan(30)
            ->and(array_filter($personal, fn (array $answer): bool => $answer['by'] === 'api' && $answer['status'] !== 403))->toBe([]);
    }
})->with([
    'all the others' => [['read', 'create', 'update', 'delete']],
    'the wildcard' => [['*']],
]);

it('gives nothing to someone who was deactivated, or is of another household', function (): void {
    sharePicked($this->sam);
    ledgerOfSam($this->household, $this->alex, $this->sam, $this->kim);
    $walk = $this->walk->with([...keepToOneself($this->sam), ...$spent = spendAlone($this->sam)]);
    $secrets = [...PICKED, PICKED_SUM, ...UNPICKED, ...historySecrets($this->sam), ...NEVER_SHOWN, ...OWN_ONLY, ...SPENT, SPENT_WITH_DINNER, SPENT_ALONE, ...$spent['expense'], PART, ...personalIds($this->sam), ...$this->sam->personalPays()->pluck('id')->all()];
    PersonalShares::set($this->sam, $this->alex, ShareLevel::All, true);

    // With their session and with a token: they get in nowhere, also after they were shared with.
    resolve(MemberManager::class)->deactivate($this->sam, $this->alex, PersonalHome::month('2026-12'));
    $answers = [...$walk->reads($this->alex->fresh()), ...$walk->writes($this->alex->fresh())];
    $in = array_filter($answers, fn (array $answer): bool => $answer['status'] === 200);
    expect(leaks($answers, $secrets))->toBe([])
        ->and(array_values(array_unique(array_column($in, 'by'))))->toEqualCanonicalizing(['html', 'json'])
        // What a guest may ask for.
        ->and(array_values(array_unique(array_column($in, 'route'))))->toEqualCanonicalizing(['login', 'password.request', 'password.reset', 'passkey.login-options', 'well-known.passkeys']);

    // Back again, with nothing shared.
    resolve(MemberManager::class)->reactivate($this->sam, $this->alex->fresh());
    expect(leaks($walk->reads($this->alex->fresh()), array_values(array_diff($secrets, [PART]))))->toBe([]);

    $stranger = User::factory()->inHousehold(Household::factory()->create())->create(['locale' => 'en']);
    expect(leaks([...$walk->reads($stranger), ...$walk->writes($stranger)], $secrets))->toBe([]);
});
