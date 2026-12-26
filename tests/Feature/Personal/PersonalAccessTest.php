<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Households\Household;
use App\Households\MemberManager;
use App\Households\MemberNotice;
use App\Models\User;
use App\Money\Money;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PaymentDirection;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use App\Personal\PersonalAccess;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalPayment;
use App\Personal\PersonalShare;
use App\Personal\PersonalShares;
use App\Personal\SharedPayments;
use App\Personal\ShareLevel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\PersonalHome;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->kim = $this->home->kim;
    $this->robin = $this->home->robin;
});

/**
 * A payment that "Visa för andra" is on for.
 */
function pickedPayment(User $owner, string $name, int $minor, string $from = '2026-01', PaymentInterval $interval = PaymentInterval::Month, string $currency = 'SEK', ?string $comment = null, ?string $lastMonth = null): PersonalPayment
{
    $payment = PersonalHome::payment($owner, $name, $minor, $from, $interval, $currency, comment: $comment, lastMonth: $lastMonth);
    resolve(PaymentEditor::class)->update($payment, $name, $comment, true, $lastMonth === null ? null : PersonalHome::month($lastMonth));

    return $payment;
}

/**
 * How the lookup of someone's personal data fails; null when it finds them.
 */
function accessFailure(User $caller, int $ownerId, ShareLevel $needs = ShareLevel::Picked): ?string
{
    try {
        expect(PersonalAccess::shared($caller, $ownerId, $needs)->id)->toBe($ownerId);

        return null;
    } catch (ModelNotFoundException $modelNotFoundException) {
        // All of it: a message or an id that differs would tell one reason from another.
        return $modelNotFoundException::class.$modelNotFoundException->getMessage().$modelNotFoundException->getModel().json_encode($modelNotFoundException->getIds());
    }
}

/**
 * A payment as those see it who picked payments are shared with, in plain values.
 *
 * @return array<string, mixed>
 */
function seenPayment(User $owner, string $name): array
{
    $payment = collect(SharedPayments::of($owner)['payments'])->sole('name', $name);

    return [
        ...$payment,
        'amount' => [$payment['amount']->minor, $payment['amount']->currency],
        'interval' => $payment['interval']->value,
        'next_month' => $payment['next_month']?->toDateString(),
        'last_payment' => $payment['last_payment']?->toDateString(),
    ];
}

function deactivateMember(User $by, User $member): void
{
    resolve(MemberManager::class)->deactivate($by, $member, PersonalHome::month('2026-12'));
}

it('finds nothing without a share', function (): void {
    $stranger = User::factory()->inHousehold(Household::factory()->create())->create();
    $missing = accessFailure($this->kim, 999_999_999);

    expect($missing)->not->toBeNull()
        ->and(accessFailure($this->kim, $this->sam->id))->toBe($missing)
        ->and(accessFailure($this->kim, $stranger->id))->toBe($missing)
        ->and(accessFailure($this->kim, $this->kim->id))->toBe($missing)
        ->and(PersonalShares::of($this->sam))->toBe([])
        ->and(PersonalShares::with($this->kim))->toBe([]);

    // Neither the other way round nor for a third person, and a manager is nobody special.
    PersonalShares::set($this->kim, $this->robin, ShareLevel::All, true);

    expect(accessFailure($this->kim, $this->robin->id))->toBe($missing)
        ->and(accessFailure($this->sam, $this->kim->id))->toBe($missing)
        ->and(accessFailure($this->robin, $this->kim->id))->toBeNull();
});

it('gives picked payments only what was picked', function (): void {
    $gym = pickedPayment($this->sam, 'Gym', 30000, comment: 'Ett år i taget');
    PersonalHome::payment($this->sam, 'Hemlig', 7654321, comment: 'Dold text');
    PersonalHome::payment($this->sam, 'Barnbidrag', 1234567, direction: PaymentDirection::In);
    PersonalHome::pay($this->sam, 8888888);
    $months = resolve(PersonalMonthEditor::class);
    $month = $months->open($this->sam, PersonalHome::month('2026-12'));
    $months->addLine($month, 'Engångsköp', PaymentDirection::Out, Money::of(5555555, 'SEK'), 'Privat not');
    $months->setLine($month->lines()->where('personal_payment_id', $gym->id)->sole(), null, 'Månadens not');
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);

    $seen = SharedPayments::of(PersonalAccess::shared($this->kim, $this->sam->id, ShareLevel::Picked));

    expect(array_keys($seen))->toBe(['payments', 'sum'])
        ->and($seen['payments'])->toHaveCount(1)
        ->and(seenPayment($this->sam, 'Gym'))->toBe([
            'name' => 'Gym',
            'amount' => [30000, 'SEK'],
            'interval' => 'month',
            'next_month' => '2026-12-01',
            'last_payment' => null,
            'comment' => 'Ett år i taget',
        ])
        ->and($seen['sum']?->equals(Money::of(30000, 'SEK')))->toBeTrue();

    // The whole answer is what it would be if nothing else existed, so nothing in it tells of the rest.
    foreach (PersonalPayment::query()->where('shared', false)->get() as $hidden) {
        DB::table('personal_month_lines')->where('personal_payment_id', $hidden->id)->delete();
        $hidden->delete();
    }

    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::table('personal_months')->delete();
    DB::table('personal_pays')->delete();
    expect(json_encode(SharedPayments::of($this->sam)))->toBe(json_encode($seen));
});

it('gives a picked collected debt as it gives any other payment', function (): void {
    $shape = fn (string $name): array => array_map(get_debug_type(...), seenPayment($this->sam, $name));
    PersonalHome::debt($this->sam)->update(['shared' => true]);
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan('Hemlig A'), PersonalHome::loan('Hemlig B', 1500000, '9', 40000)], from: '2026-12');
    $debt->update(['shared' => true]);

    expect($shape('Samlingslånet'))->toBe($shape('Privatlån'))
        ->and(seenPayment($this->sam, 'Samlingslånet')['amount'])->toBe([180000, 'SEK'])
        ->and(json_encode(SharedPayments::of($this->sam)))->not->toContain('Hemlig')
        ->and(json_encode(SharedPayments::of($this->sam)))->not->toContain('collected');
});

it('gives an empty answer when nothing is picked', function (): void {
    PersonalHome::payment($this->sam, 'Hemlig', 7654321, currency: 'EUR');

    $seen = SharedPayments::of($this->sam);

    expect($seen['payments'])->toBe([])->and($seen['sum']?->equals(Money::zero('SEK')))->toBeTrue();
});

it('shows the planned amount when another was paid', function (): void {
    $gym = pickedPayment($this->sam, 'Gym', 30000);
    $months = resolve(PersonalMonthEditor::class);
    $month = $months->open($this->sam, PersonalHome::month('2026-12'));
    $before = json_encode(SharedPayments::of($this->sam));

    $months->setLine($month->lines()->where('personal_payment_id', $gym->id)->sole(), Money::of(12345, 'SEK'), 'Månadens not');

    expect(seenPayment($this->sam, 'Gym')['amount'])->toBe([30000, 'SEK'])
        ->and(json_encode(SharedPayments::of($this->sam)))->toBe($before);

    $months->close($month, true);

    expect(json_encode(SharedPayments::of($this->sam)))->toBe($before);
});

it('shows the amount of the next payment and sums what is due this month', function (): void {
    pickedPayment($this->sam, 'Mobil', 29900, lastMonth: '2027-03');
    $insurance = pickedPayment($this->sam, 'Bilförsäkring', 240000, '2026-03', PaymentInterval::Year);
    resolve(PaymentEditor::class)->setPrice($insurance, new PaymentPrice(PersonalHome::month('2027-03'), Money::of(130000, 'SEK'), PaymentInterval::HalfYear));
    pickedPayment($this->sam, 'Kurs', 50000, '2026-12', PaymentInterval::Once);
    // Over, one by its last month and one because it was paid once.
    pickedPayment($this->sam, 'Tidning', 9900, '2026-01', PaymentInterval::Quarter, lastMonth: '2026-08');
    pickedPayment($this->sam, 'Resa', 70000, '2026-05', PaymentInterval::Once);

    $figures = fn (string $name): array => array_slice(array_values(seenPayment($this->sam, $name)), 1, 4);

    expect($figures('Mobil'))->toBe([[29900, 'SEK'], 'month', '2026-12-01', '2027-03-01'])
        ->and($figures('Bilförsäkring'))->toBe([[130000, 'SEK'], 'half_year', '2027-03-01', null])
        ->and($figures('Kurs'))->toBe([[50000, 'SEK'], 'once', '2026-12-01', null])
        ->and($figures('Tidning'))->toBe([[9900, 'SEK'], 'quarter', null, '2026-07-01'])
        ->and($figures('Resa'))->toBe([[70000, 'SEK'], 'once', null, null])
        ->and(SharedPayments::of($this->sam)['sum']?->minor)->toBe(29900 + 50000);
});

it('shows a payment that has not started without summing it', function (): void {
    pickedPayment($this->sam, 'Gym', 30000);
    pickedPayment($this->sam, 'Kurs', 50000, '2027-02');

    expect(seenPayment($this->sam, 'Kurs'))->toMatchArray(['amount' => [50000, 'SEK'], 'interval' => 'month', 'next_month' => '2027-02-01'])
        ->and(SharedPayments::of($this->sam)['sum']?->minor)->toBe(30000);
});

it('never shows a price that starts after a last month that was moved earlier', function (string $lastMonth, ?string $next): void {
    $gym = pickedPayment($this->sam, 'Gym', 30000);
    resolve(PaymentEditor::class)->setPrice($gym, new PaymentPrice(PersonalHome::month('2027-03'), Money::of(7654321, 'SEK'), PaymentInterval::Year));
    resolve(PaymentEditor::class)->update($gym, 'Gym', null, true, PersonalHome::month($lastMonth));

    expect(seenPayment($this->sam, 'Gym'))->toMatchArray([
        'amount' => [30000, 'SEK'],
        'interval' => 'month',
        'next_month' => $next,
        'last_payment' => $lastMonth.'-01',
    ]);
})->with([
    'an end to come' => ['2027-02', '2026-12-01'],
    'an end that has passed' => ['2026-10', null],
]);

it('leaves out a payment that was deleted while it was read', function (): void {
    pickedPayment($this->sam, 'Gym', 30000);
    $gone = pickedPayment($this->sam, 'Kurs', 50000);
    // The payments are read first and their prices after: all that is left of one deleted in between.
    DB::table('personal_payment_prices')->where('personal_payment_id', $gone->id)->delete();

    $seen = SharedPayments::of($this->sam);

    expect(array_column($seen['payments'], 'name'))->toBe(['Gym'])
        ->and($seen['sum']?->minor)->toBe(30000);
});

it('has no sum when a rate is missing among the shared payments only', function (): void {
    Http::fake(['*' => Http::response(status: 500)]);
    pickedPayment($this->sam, 'Gym', 30000);
    PersonalHome::payment($this->sam, 'Hemlig', 1000, currency: 'EUR');
    // Not due this month, so no rate is needed for it.
    pickedPayment($this->sam, 'Domän', 1000, '2026-03', PaymentInterval::Year, 'EUR');

    // Nothing needs none either.
    pickedPayment($this->sam, 'Prova gratis', 0, currency: 'EUR');

    expect(SharedPayments::of($this->sam)['sum']?->minor)->toBe(30000);
    Http::assertNothingSent();

    pickedPayment($this->sam, 'Musik', 1000, currency: 'EUR');

    expect(SharedPayments::of($this->sam)['sum'])->toBeNull()
        ->and(seenPayment($this->sam, 'Musik')['amount'])->toBe([1000, 'EUR']);

    PersonalHome::euro('2026-12-01', '11.0');

    expect(SharedPayments::of($this->sam)['sum']?->minor)->toBe(30000 + 11000);
});

it('gives the whole page to someone it is shared with', function (): void {
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    PersonalShares::set($this->robin, $this->kim, ShareLevel::Picked);

    expect(accessFailure($this->kim, $this->sam->id, ShareLevel::All))->toBeNull()
        ->and(accessFailure($this->kim, $this->sam->id, ShareLevel::Picked))->toBeNull()
        ->and(PersonalShares::of($this->sam))->toBe([$this->kim->id => ShareLevel::All])
        ->and(array_map(fn (array $share): array => [$share['owner']->id, $share['level']], PersonalShares::with($this->kim)))
        ->toBe([[$this->sam->id, ShareLevel::All], [$this->robin->id, ShareLevel::Picked]]);
});

it('stops at once when sharing is lowered or ended', function (): void {
    $missing = accessFailure($this->kim, 999_999_999);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    PersonalShares::set($this->sam, $this->robin, ShareLevel::All, true);

    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);

    expect(accessFailure($this->kim, $this->sam->id, ShareLevel::All))->toBe($missing)
        ->and(accessFailure($this->kim, $this->sam->id, ShareLevel::Picked))->toBeNull()
        ->and(PersonalShares::of($this->sam))->toBe([$this->kim->id => ShareLevel::Picked, $this->robin->id => ShareLevel::All]);

    PersonalShares::set($this->sam, $this->kim, null);
    // Ending what has ended is no error.
    PersonalShares::set($this->sam, $this->kim, null);

    expect(accessFailure($this->kim, $this->sam->id))->toBe($missing)
        ->and(PersonalShares::with($this->kim))->toBe([])
        ->and(PersonalShares::of($this->sam))->toBe([$this->robin->id => ShareLevel::All]);
});

it('refuses oneself, a deactivated member and another household', function (?ShareLevel $level): void {
    $gone = User::factory()->inHousehold($this->home->household)->deactivated()->create();
    $stranger = User::factory()->inHousehold(Household::factory()->create())->create();
    $homeless = User::factory()->create();

    expect(fn (): ?PersonalShare => PersonalShares::set($this->sam, $this->sam, $level))->toThrow(PersonalChangeRefused::class, 'You cannot share with yourself.')
        ->and(fn (): ?PersonalShare => PersonalShares::set($this->sam, $gone, $level))->toThrow(PersonalChangeRefused::class, 'The member is deactivated, so nothing can be shared with them.')
        ->and(fn (): ?PersonalShare => PersonalShares::set($this->sam, $stranger, $level))->toThrow(ModelNotFoundException::class)
        ->and(fn (): ?PersonalShare => PersonalShares::set($homeless, User::factory()->create(), $level))->toThrow(ModelNotFoundException::class)
        ->and(fn (): ?PersonalShare => PersonalShares::set($gone, $this->sam, $level))->toThrow(ModelNotFoundException::class)
        ->and(PersonalShare::query()->count())->toBe(0);
})->with([ShareLevel::Picked, ShareLevel::All, null]);

it('gives nothing through a share that is left with someone deactivated or in another household', function (Closure $change): void {
    $missing = accessFailure($this->kim, 999_999_999);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    $caller = $this->kim->fresh();

    // Past the member manager, which would have deleted the share. The caller's model is from before.
    $change($this->sam, $this->kim);

    expect(PersonalShare::query()->count())->toBe(1)
        ->and(accessFailure($caller, $this->sam->id))->toBe($missing)
        ->and(PersonalShares::of($this->sam))->toBe([])
        ->and(PersonalShares::with($caller))->toBe([]);
})->with([
    'the owner deactivated' => [fn (User $owner) => $owner->forceFill(['deactivated_at' => now()])->save()],
    'the recipient deactivated' => [fn (User $owner, User $recipient) => $recipient->forceFill(['deactivated_at' => now()])->save()],
    'another household' => [fn (User $owner, User $recipient) => $recipient->update(['household_id' => Household::factory()->create()->id])],
    'no household' => [function (User $owner, User $recipient): void {
        $owner->update(['household_id' => null]);
        $recipient->update(['household_id' => null]);
    }],
]);

it('stays ended after a reactivation', function (): void {
    $alex = User::factory()->inHousehold($this->home->household)->contributor()->create(['name' => 'Alex']);
    PersonalShares::set($this->sam, $alex, ShareLevel::All, true);
    PersonalShares::set($alex, $this->kim, ShareLevel::Picked);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    pickedPayment($alex, 'Gym', 30000);

    deactivateMember($this->sam, $alex);

    expect(PersonalShare::query()->sole()->recipient_id)->toBe($this->kim->id);

    resolve(MemberManager::class)->reactivate($this->sam, $alex);

    expect(accessFailure($alex, $this->sam->id))->not->toBeNull()
        ->and(accessFailure($this->kim, $alex->id))->not->toBeNull()
        ->and(accessFailure($this->kim, $this->sam->id))->toBeNull()
        // The payments are kept, and still picked.
        ->and($alex->personalPayments()->sole()->shared)->toBeTrue();
});

it('goes by the members as they are once their rows are locked', function (string $who): void {
    $alex = User::factory()->inHousehold($this->home->household)->contributor()->create(['name' => 'Alex']);
    [$owner, $recipient] = $who === 'owner' ? [$alex, $this->sam] : [$this->sam, $alex];
    $done = false;
    Event::listen(function (TransactionBeginning $event) use (&$done, $alex): void {
        if (! $done) {
            $done = true;
            // What a manager's request did after this one had read both.
            $alex->newQuery()->whereKey($alex->id)->update(['deactivated_at' => now()]);
        }
    });

    expect(fn (): ?PersonalShare => PersonalShares::set($owner, $recipient, ShareLevel::All, true))->toThrow($who === 'owner' ? ModelNotFoundException::class : PersonalChangeRefused::class)
        ->and($done)->toBeTrue()
        ->and(PersonalShare::query()->count())->toBe(0);
})->with(['owner', 'recipient']);

it('locks both people in id order before anything else, and nothing of the household', function (?ShareLevel $level): void {
    PersonalShares::set($this->kim, $this->sam, ShareLevel::Picked);
    $outside = DB::transactionLevel();
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = [$query->sql, DB::transactionLevel()];
    });

    PersonalShares::set($this->kim, $this->sam, $level);

    expect($statements[0][0])->toStartWith('select * from "users" where')->toEndWith('order by "id" asc for no key update')
        ->and(min(array_column($statements, 1)))->toBeGreaterThan($outside);

    foreach (array_slice(array_column($statements, 0), 1) as $sql) {
        expect($sql)->toContain('"personal_shares"')->not->toContain('for update')
            ->not->toContain('for no key update')
            ->not->toContain('for share')
            ->not->toContain('for key share');
    }
})->with([ShareLevel::All, null]);

it('writes no household history', function (): void {
    $before = [Audit::query()->count(), MemberNotice::query()->count()];

    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);
    PersonalShares::set($this->sam, $this->kim, null);

    expect([Audit::query()->count(), MemberNotice::query()->count()])->toBe($before);

    // A deactivation leaves the same trace whether or not anything was shared.
    $trace = function (bool $shared): array {
        $alex = User::factory()->inHousehold($this->home->household)->contributor()->notContributing()->create(['name' => 'Alex']);
        $last = (int) Audit::query()->max('id');

        if ($shared) {
            PersonalShares::set($this->sam, $alex, ShareLevel::All, true);
            PersonalShares::set($alex, $this->sam, ShareLevel::All, true);
        }

        deactivateMember($this->sam, $alex);

        return Audit::query()->where('id', '>', $last)->orderBy('id')->get()
            ->map(fn (Audit $audit): array => $audit->only(['auditable_type', 'event', 'old_values', 'new_values']))->all();
    };

    expect($trace(true))->toBe($trace(false))->not->toBeEmpty();
});

it('refuses rows the database checks do not allow', function (array $values, string $constraint): void {
    $row = ['owner_id' => $this->sam->id, 'recipient_id' => $this->kim->id, 'level' => 'picked', 'includes_expenses' => false];
    DB::table('personal_shares')->insert($row);

    expect(fn (): mixed => DB::transaction(fn (): bool => DB::table('personal_shares')->insert([...$row, 'recipient_id' => $this->robin->id, ...array_map(fn (string $value): mixed => $this->{$value}->id ?? $value, $values)])))
        ->toThrow(QueryException::class, $constraint);
})->with([
    'a level that does not exist' => [['level' => 'everything'], 'personal_shares_level_known'],
    'with oneself' => [['recipient_id' => 'sam'], 'personal_shares_not_with_oneself'],
    'twice with the same person' => [['recipient_id' => 'kim'], 'personal_shares_owner_id_recipient_id_unique'],
]);

it('removes the shares in both directions with the user', function (): void {
    PersonalShares::set($this->robin, $this->sam, ShareLevel::All, true);
    PersonalShares::set($this->kim, $this->robin, ShareLevel::Picked);
    PersonalShares::set($this->kim, $this->sam, ShareLevel::Picked);

    $this->robin->delete();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect(PersonalShare::query()->sole()->owner_id)->toBe($this->kim->id);
});
