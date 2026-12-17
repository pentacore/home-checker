<?php

declare(strict_types=1);

use App\Households\Contact;
use App\Households\Household;
use App\Ledger\Balance;
use App\Ledger\BalanceCalculator;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\LedgerEntry;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Models\User;
use App\Money\Money;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->mormor = Contact::factory()->for($this->household)->create(['name' => 'Mormor']);
});

function balMember(User $user): Party
{
    return Party::of(PartyType::Member, $user->id);
}

function balContact(Contact $contact): Party
{
    return Party::of(PartyType::Contact, $contact->id);
}

/**
 * Records an equal split expense paid by $payer over $holders.
 *
 * @param  list<Party>  $holders
 */
function balExpense(Household $household, User $payer, int $total, array $holders, string $currency = 'SEK'): LedgerEntry
{
    return resolve(EntryRecorder::class)->record($household, $payer, [
        'kind' => EntryKind::Expense,
        'occurred_on' => '2026-12-10',
        'description' => 'Expense',
        'payer' => balMember($payer),
        'total_minor' => $total,
        'currency' => $currency,
        'split' => SplitMode::Equal,
        'parts' => array_map(fn (Party $party): array => ['party' => $party], $holders),
    ]);
}

/**
 * Records money moving from $from to $to, as an IOU or, as a payment, the settling of one.
 */
function balMoney(Household $household, EntryKind $kind, User $from, Party $to, int $total): LedgerEntry
{
    return resolve(EntryRecorder::class)->record($household, $from, [
        'kind' => $kind,
        'occurred_on' => '2026-12-11',
        'description' => 'Money',
        'payer' => balMember($from),
        'total_minor' => $total,
        'currency' => 'SEK',
        'split' => SplitMode::Equal,
        'parts' => [['party' => $to]],
    ]);
}

it('nets both directions per pair', function (): void {
    // Sam paid 100 kr for both: Alex owes him 50 kr. Alex paid 30 kr for both: he owes her 15 kr.
    balExpense($this->household, $this->sam, 10000, [balMember($this->sam), balMember($this->alex)]);
    balExpense($this->household, $this->alex, 3000, [balMember($this->sam), balMember($this->alex)]);

    $pairs = BalanceCalculator::for($this->household)->pairs();

    expect($pairs)->toHaveCount(1)
        ->and($pairs[0])->toBeInstanceOf(Balance::class)
        ->and($pairs[0]->creditor->equals(balMember($this->sam)))->toBeTrue()
        ->and($pairs[0]->debtor->equals(balMember($this->alex)))->toBeTrue()
        ->and($pairs[0]->amount->equals(Money::of(3500, 'SEK')))->toBeTrue()
        ->and($pairs[0]->entries)->toBe(2)
        ->and(BalanceCalculator::for($this->household)->between(balMember($this->sam), balMember($this->alex))->minor)->toBe(3500)
        ->and(BalanceCalculator::for($this->household)->between(balMember($this->alex), balMember($this->sam))->minor)->toBe(-3500)
        ->and(BalanceCalculator::for($this->household)->between(balMember($this->alex), balMember($this->sam))->currency)->toBe('SEK');
});

it('is zero after a full settle up', function (): void {
    balExpense($this->household, $this->sam, 10000, [balMember($this->sam), balMember($this->alex)]);
    balExpense($this->household, $this->alex, 3000, [balMember($this->sam), balMember($this->alex)]);

    balMoney($this->household, EntryKind::Payment, $this->alex, balMember($this->sam), 3500);

    expect(BalanceCalculator::for($this->household)->pairs())->toBe([])
        ->and(BalanceCalculator::for($this->household)->between(balMember($this->sam), balMember($this->alex))->isZero())->toBeTrue();
});

it('flips the direction when a payment exceeds the debt', function (): void {
    balExpense($this->household, $this->sam, 10000, [balMember($this->sam), balMember($this->alex)]);

    // Alex owes 50 kr and pays 80 kr: now Sam owes her 30 kr.
    balMoney($this->household, EntryKind::Payment, $this->alex, balMember($this->sam), 8000);

    $pairs = BalanceCalculator::for($this->household)->pairs();

    expect($pairs)->toHaveCount(1)
        ->and($pairs[0]->creditor->equals(balMember($this->alex)))->toBeTrue()
        ->and($pairs[0]->debtor->equals(balMember($this->sam)))->toBeTrue()
        ->and($pairs[0]->amount->minor)->toBe(3000);
});

it('treats an iou as a debt of the borrower', function (): void {
    balMoney($this->household, EntryKind::Debt, $this->sam, balContact($this->mormor), 25000);

    $pairs = BalanceCalculator::for($this->household)->pairs();

    expect($pairs)->toHaveCount(1)
        ->and($pairs[0]->creditor->equals(balMember($this->sam)))->toBeTrue()
        ->and($pairs[0]->debtor->equals(balContact($this->mormor)))->toBeTrue()
        ->and($pairs[0]->amount->minor)->toBe(25000);
});

it('ignores the payers own share', function (): void {
    balExpense($this->household, $this->alex, 10000, [balMember($this->alex), balMember($this->sam), balContact($this->mormor)]);

    $pairs = BalanceCalculator::for($this->household)->pairs();
    $keys = array_map(fn (Balance $balance): string => $balance->creditor->key().'<-'.$balance->debtor->key(), $pairs);

    // Three shares of 3334, 3333 and 3333: Alex's own 3334 is nobody's debt.
    expect($pairs)->toHaveCount(2)
        ->and($keys)->toEqualCanonicalizing(['member:'.$this->alex->id.'<-member:'.$this->sam->id, 'member:'.$this->alex->id.'<-contact:'.$this->mormor->id])
        ->and(array_sum(array_map(fn (Balance $balance): int => $balance->amount->minor, $pairs)))->toBe(6666);
});

it('lists only non zero pairs and counts the entries', function (): void {
    // Sam and Alex cancel out exactly; Mormor owes Sam over two entries.
    balExpense($this->household, $this->sam, 4000, [balMember($this->sam), balMember($this->alex)]);
    balExpense($this->household, $this->alex, 4000, [balMember($this->sam), balMember($this->alex)]);
    balExpense($this->household, $this->sam, 3000, [balMember($this->sam), balContact($this->mormor)]);
    balExpense($this->household, $this->sam, 1000, [balContact($this->mormor)]);

    $pairs = BalanceCalculator::for($this->household)->pairs();

    expect($pairs)->toHaveCount(1)
        ->and($pairs[0]->creditor->equals(balMember($this->sam)))->toBeTrue()
        ->and($pairs[0]->debtor->equals(balContact($this->mormor)))->toBeTrue()
        ->and($pairs[0]->amount->minor)->toBe(2500)
        ->and($pairs[0]->entries)->toBe(2)
        ->and(BalanceCalculator::for($this->household)->between(balMember($this->sam), balMember($this->alex))->minor)->toBe(0);
});

it('is recomputed after an entry is deleted', function (): void {
    $first = balExpense($this->household, $this->sam, 10000, [balMember($this->sam), balMember($this->alex)]);
    balExpense($this->household, $this->sam, 2000, [balMember($this->sam), balMember($this->alex)]);

    expect(BalanceCalculator::for($this->household)->between(balMember($this->sam), balMember($this->alex))->minor)->toBe(6000);

    resolve(EntryRecorder::class)->remove($first);

    $calculator = BalanceCalculator::for($this->household);

    expect($calculator->between(balMember($this->sam), balMember($this->alex))->minor)->toBe(1000)
        ->and($calculator->pairs()[0]->entries)->toBe(1);
});

it('never mixes households', function (): void {
    $other = Household::factory()->create(['name' => 'Other']);
    $anna = User::factory()->inHousehold($other)->create(['name' => 'Anna']);
    $bo = User::factory()->inHousehold($other)->create(['name' => 'Bo']);

    balExpense($other, $anna, 9000, [balMember($anna), balMember($bo)]);
    balExpense($this->household, $this->sam, 2000, [balMember($this->sam), balMember($this->alex)]);

    $own = BalanceCalculator::for($this->household)->pairs();
    $theirs = BalanceCalculator::for($other)->pairs();

    expect($own)->toHaveCount(1)
        ->and($own[0]->amount->minor)->toBe(1000)
        ->and($theirs)->toHaveCount(1)
        ->and($theirs[0]->amount->minor)->toBe(4500)
        ->and(BalanceCalculator::for($this->household)->between(balMember($anna), balMember($bo))->isZero())->toBeTrue();
});

it('counts a foreign entry in the base currency from its stored sek shares', function (): void {
    Http::fake(['api.frankfurter.dev/*' => Http::response('{"amount":1.0,"base":"EUR","date":"2026-12-10","rates":{"SEK":11.5}}')]);

    balExpense($this->household, $this->sam, 1000, [balMember($this->sam), balMember($this->alex)], 'EUR');

    $pairs = BalanceCalculator::for($this->household)->pairs();

    // 10 EUR at 11.5 is 115 SEK, half of it is Alex's.
    expect($pairs)->toHaveCount(1)
        ->and($pairs[0]->amount->equals(Money::of(5750, 'SEK')))->toBeTrue();
});
