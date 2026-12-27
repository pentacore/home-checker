<?php

declare(strict_types=1);

use App\Costs\LineConverter;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PaymentInterval;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalPayment;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Tests\Support\PersonalHome;

/*
 * The pages about debts on a phone and on a wide screen, in both languages: each kind is added, a payment is tried and
 * used, and nothing on the pages of someone else changes anything. The figures are those of the design.
 */

const DEBTS_FIT = 'document.documentElement.scrollWidth <= window.innerWidth';

const DEBT_DIALOG_FITS = <<<'JS'
    (() => {
        const dialog = document.querySelector('[role="dialog"]');
        const box = dialog.getBoundingClientRect();

        return box.left >= 0 && box.right <= window.innerWidth && dialog.scrollWidth <= dialog.clientWidth;
    })()
    JS;

/** The buttons and fields in the page itself, besides those that only show more of it, such as the period of the history. */
const DEBT_CONTROLS = "[...document.querySelectorAll('main button:not([data-sidebar], [data-testid=\"more-months\"], [data-history-open]), main input:not([name=\"history-period\"]), main form')].length";

dataset('debt screens', [
    'phone, Swedish' => [375, 'sv'],
    'phone, English' => [375, 'en'],
    'desktop, Swedish' => [1280, 'sv'],
    'desktop, English' => [1280, 'en'],
]);

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 404)]);

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->kim = $this->home->kim;
});

function debtsSignIn(mixed $test, User $user, string $locale = 'sv'): void
{
    User::query()->update(['locale' => $locale]);
    $test->actingAs($user->refresh())->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()]);
}

/** The page at a width, once it is drawn. */
function debtsPage(mixed $visit, int $width = 375): mixed
{
    $page = $visit->resize($width, 812)->assertNoSmoke();
    $page->script(pageRenderedScript());

    return $page;
}

/** The text of an element with ordinary spaces, or of the whole page. */
function debtsText(mixed $page, string $selector = 'main'): string
{
    return (string) $page->script('(document.querySelector('.json_encode($selector, JSON_THROW_ON_ERROR).')?.innerText ?? "").replace(/\s+/g, " ").trim()');
}

function waitForDebts(mixed $page, string $condition): void
{
    $page->script(waitUntilScript($condition));
}

function waitForDebtsText(mixed $page, string $selector, string $text): void
{
    waitForDebts($page, '(document.querySelector('.json_encode($selector, JSON_THROW_ON_ERROR).')?.innerText ?? "").replace(/\s+/g, " ").includes('.json_encode($text, JSON_THROW_ON_ERROR).')');
}

function debtsShot(mixed $page, string $name, int $width, string $locale = 'sv'): void
{
    // Without the fade of a dialog, and once the curve has stopped moving.
    $page->script(waitUntilScript('document.getAnimations().every((animation) => animation.playState !== "running")'));
    $page->script(waitUntilScript(<<<'JS'
        (() => {
            const drawn = [...document.querySelectorAll('[data-testid="debt-curve"] svg path')].map((path) => path.getAttribute('d')).join();

            if (window.debtCurve?.drawn !== drawn) {
                window.debtCurve = { drawn, since: performance.now() };
            }

            return drawn === '' || performance.now() - window.debtCurve.since > 700;
        })()
        JS));
    $page->screenshot(! $page->script("document.querySelector('[role=\"dialog\"]') !== null"), "debts-{$name}-{$width}-{$locale}");
}

function chooseDebt(mixed $page, string $field, string $choice): void
{
    $page->click($field);
    $page->click("[role=\"option\"]:has-text(\"{$choice}\")");
    waitForDebts($page, "!document.querySelector('[role=\"option\"]')");
}

/** Sends what is typed in the dialog and waits until it is gone. */
function saveDebt(mixed $page, string $button): void
{
    $page->click("[data-testid=\"{$button}\"]");
    waitForDebts($page, "!document.querySelector('[role=\"dialog\"]')");
}

it('says what the page is for when there are no debts', function (int $width, string $locale): void {
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit('/personal/debts'), $width);
    debtsShot($page, 'none', $width, $locale);

    expect(debtsText($page, 'h1'))->toBe($locale === 'sv' ? 'Mina skulder' : 'My debts')
        ->and(debtsText($page, '[data-testid="no-debts"]'))->toContain($locale === 'sv' ? 'Här finns inga skulder' : 'There are no debts here')
        ->and($page->script(DEBTS_FIT))->toBeTrue();
})->with('debt screens');

it('adds an instalment without a word about cards or quarters', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    resolve(PersonalShares::class)->set($this->sam, $this->kim, ShareLevel::All);
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit('/personal/debts'), $width);
    $page->click('[data-testid="add-debt"]');
    waitForDebts($page, "document.querySelector('[data-testid=\"kind-instalment\"]')");
    debtsShot($page, 'add-start', $width, $locale);

    $page->click('[data-testid="kind-instalment"]');
    waitForDebts($page, "document.querySelector('#debt-name')");
    expect($page->script("document.querySelector('#debt-percent').value"))->toBe('0')
        ->and(debtsText($page, '[data-testid="seen-by"]'))->toContain('Kim')
        ->and((bool) preg_match('/faktur|kvartal|köp |bill|quarter|purchase/i', (string) preg_replace('/^.*?(Namn|Name)/s', '', debtsText($page, '[role="dialog"]'))))->toBeFalse();

    // Nothing is entered yet: each field says so itself.
    $page->click('[data-testid="save-debt"]');
    waitForDebtsText($page, '[role="dialog"]', $sv ? 'Ange ett namn.' : 'Enter a name.');
    debtsShot($page, 'add-errors', $width, $locale);

    $page->type('#debt-name', 'Soffan');
    chooseDebt($page, '#debt-knows', $sv ? 'Hur många' : 'How many');
    $page->type('#debt-payments-left', '6');
    $page->type('#debt-fee', '5');
    $page->type('#debt-plan-amount', '505');
    expect(debtsText($page, '[role="dialog"]'))->toContain($sv ? 'Då är 3 000,00 kr kvar.' : 'That is SEK 3,000.00 left.')
        ->and($page->script(DEBT_DIALOG_FITS))->toBeTrue();
    debtsShot($page, 'add-instalment', $width, $locale);

    saveDebt($page, 'save-debt');
    waitForDebtsText($page, '[data-debt="Soffan"]', $sv ? 'klart maj 2027' : 'paid off in May 2027');
    debtsShot($page, 'one', $width, $locale);

    expect(debtsText($page, '[data-debt="Soffan"]'))->toContain($sv ? 'kvar 3 000,00 kr' : 'SEK 3,000.00 left', $sv ? '505,00 kr/mån' : 'SEK 505.00 a month')
        ->and($page->script(DEBTS_FIT))->toBeTrue();
})->with('debt screens');

it('adds a card, a student loan and another loan with what each needs', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit('/personal/debts'), $width);

    $page->click('[data-testid="add-debt"]');
    $page->click('[data-testid="kind-card"]');
    waitForDebts($page, "document.querySelector('#debt-plan-purchases')");
    // A card is paid each month, and never shown to others by itself.
    expect($page->script("document.querySelectorAll('#debt-plan-interval, #debt-shared, #debt-plan-amount').length"))->toBe(0);
    $page->type('#debt-name', 'Kreditkort');
    $page->type('#debt-amount', '10000');
    $page->type('#debt-percent', '18');
    chooseDebt($page, '#debt-plan-way', $sv ? 'Lägsta belopp' : 'The lowest amount');
    $page->type('#debt-plan-percent', '5');
    $page->type('#debt-plan-amount', '500');
    $page->type('#debt-plan-purchases', '0');
    debtsShot($page, 'add-card', $width, $locale);
    expect($page->script(DEBT_DIALOG_FITS))->toBeTrue();
    saveDebt($page, 'save-debt');
    waitForDebts($page, "document.querySelector('[data-debt=\"Kreditkort\"]')");

    $page->click('[data-testid="add-debt"]');
    $page->click('[data-testid="kind-student"]');
    waitForDebts($page, "document.querySelector('#debt-plan-due')");
    $page->type('#debt-name', 'Studielån');
    $page->type('#debt-amount', '100000');
    $page->type('#debt-percent', $sv ? '1,981' : '1.981');
    $page->type('#debt-plan-amount', '2500');
    $page->fill('#debt-plan-due', '2027-02');
    debtsShot($page, 'add-student', $width, $locale);
    expect($page->script(DEBT_DIALOG_FITS))->toBeTrue();
    saveDebt($page, 'save-debt');
    waitForDebts($page, "document.querySelector('[data-debt=\"Studielån\"]')");

    $page->click('[data-testid="add-debt"]');
    $page->click('[data-testid="kind-loan"]');
    waitForDebts($page, "document.querySelector('#debt-plan-way')");
    $page->type('#debt-name', 'Billån');
    $page->type('#debt-amount', '60000');
    $page->type('#debt-percent', '6');
    chooseDebt($page, '#debt-plan-way', $sv ? 'Rak amortering' : 'Straight amortisation');
    $page->type('#debt-plan-amount', '1000');
    // What a straight one tells is said where it is shown to others.
    expect(debtsText($page, '#debt-shared-help'))->toContain($sv ? 'den sista betalningen visar vad som var kvar' : 'the last payment shows what was left')
        ->toContain($sv ? 'Med rak amortering går det också att räkna ut ungefär vad du är skyldig' : 'With straight amortisation the amounts also tell them roughly what you owe');
    $page->click('#debt-paid');
    debtsShot($page, 'add-loan', $width, $locale);
    saveDebt($page, 'save-debt');
    waitForDebts($page, "document.querySelector('[data-debt=\"Billån\"]')");
    debtsShot($page, 'all-kinds', $width, $locale);

    $debts = PersonalDebt::query()->with(['plans', 'balances'])->get()->keyBy('name');

    expect($debts['Kreditkort']->plans->sole()->way)->toBe(PaymentWay::Lowest)
        ->and($debts['Studielån']->plans->sole()->interval)->toBe(PaymentInterval::Quarter)
        ->and($debts['Studielån']->plans->sole()->due_from->format('Y-m'))->toBe('2027-02')
        // This month's payment is made, so it counts from the next.
        ->and($debts['Billån']->balances->sole()->month->format('Y-m'))->toBe('2027-01')
        ->and($page->script(DEBTS_FIT))->toBeTrue();
})->with('debt screens');

it('tries a payment, says what it replaces and uses it', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::debt($this->sam);
    resolve(DebtEditor::class)->setPlan($debt, PersonalHome::plan('2027-06', 120000), replaceLater: false);
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);
    waitForDebts($page, "document.querySelector('[data-testid=\"debt-curve\"] svg path')");
    debtsShot($page, 'debt', $width, $locale);
    expect(debtsText($page, '[data-testid="paying"]'))->toBe($sv ? '1 000,00 kr/mån' : 'SEK 1,000.00 a month')
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    $page->type('#try-amount', '1500');
    waitForDebtsText($page, '[data-testid="tried-outcome"]', $sv ? 'Klart februari 2028 · ränta 1 574,03 kr' : 'Paid off in February 2028 · interest SEK 1,574.03');
    waitForDebts($page, "document.querySelectorAll('[data-testid=\"debt-curve\"] svg path').length > 1");
    debtsShot($page, 'try', $width, $locale);

    expect(debtsText($page, '[data-testid="replaces"]'))->toContain($sv ? 'juni 2027' : 'June 2027')
        ->and($page->script("document.querySelector('[data-testid=\"announcement\"]').textContent.replace(/\\s+/g, ' ')"))->toContain($sv ? 'klart februari 2028' : 'paid off in February 2028', $sv ? '. Om du använder den ersätter den betalningarna som du har lagt in från: juni 2027.' : '. If you use it, it takes the place of the payments you have entered from: June 2027.')
        // Nothing is changed by a try.
        ->and($debt->plans()->count())->toBe(2)
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    $page->click('[data-testid="use"]');
    waitForDebtsText($page, '[data-testid="paying"]', $sv ? '1 500,00 kr/mån' : 'SEK 1,500.00 a month');
    waitForDebts($page, "document.activeElement === document.querySelector('[data-testid=\"paying\"]')");

    expect($debt->plans()->sole()->amount_minor)->toBe(150000)
        ->and($page->script("document.querySelector('#try-amount').value"))->toBe('')
        ->and($page->script("document.querySelectorAll('[data-testid=\"tried\"]').length"))->toBe(0);
})->with('debt screens');

it("keeps the server's words and drops a try that is not finished", function (int $width): void {
    $debt = PersonalHome::debt($this->sam);
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);

    $page->type('#try-amount', '15x');
    waitForDebtsText($page, '[data-testid="try"]', 'Ange ett belopp som');
    expect($page->script("document.querySelectorAll('[data-testid=\"tried\"]').length"))->toBe(0);

    // A new balance before the debt began is refused by the server.
    $page->click('[data-testid="new-balance"]');
    waitForDebts($page, "document.querySelector('#balance-amount')");
    $page->type('#balance-amount', '19000');
    $page->fill('#balance-month', '2026-10');
    $page->click('[data-testid="save-balance"]');
    // Beside the month, in words about a loan.
    waitForDebtsText($page, 'div:has(> #balance-month) [data-slot="input-error"]', 'Skulden är inlagd från en senare månad.');
    debtsShot($page, 'balance-refused', $width);
    expect($page->script("document.querySelectorAll('[role=\"dialog\"] [data-testid=\"api-action-alert\"]').length"))->toBe(0);
    expect($page->script(DEBT_DIALOG_FITS))->toBeTrue();

    $page->fill('#balance-month', '2026-12');
    saveDebt($page, 'save-balance');
    waitForDebtsText($page, '[data-testid="left"]', '19 000,00 kr');
})->with([375, 1280]);

it('warns of a debt that is never paid off, with the lowest payment that does it', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::debt($this->sam, plan: PersonalHome::plan(minor: 15000));
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit('/personal/debts'), $width);
    debtsShot($page, 'never-list', $width, $locale);

    expect(debtsText($page, '[data-testid="debt-warning"]'))->toContain($sv ? 'Blir aldrig betald med den här betalningen' : 'Never paid off with this payment', $sv ? 'kr/mån' : 'a month')
        ->and(debtsText($page, '[data-figure="debt-free"]'))->toContain('–', 'Privatlån')
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    $page->click('[data-debt="Privatlån"] a');
    waitForDebts($page, "document.querySelector('[data-testid=\"try-lowest\"]')");
    $page->click('[data-testid="try-lowest"]');
    waitForDebts($page, "document.querySelector('[data-testid=\"tried-outcome\"]')");
    debtsShot($page, 'never-try', $width, $locale);

    expect(debtsText($page, '[data-testid="outcome"]'))->toBe($sv ? 'Blir aldrig betald med den här betalningen' : 'Never paid off with this payment')
        ->and(debtsText($page, '[data-testid="tried-outcome"]'))->toContain($sv ? 'Klart' : 'Paid off')
        ->and($page->script(DEBTS_FIT))->toBeTrue()
        ->and($debt->plans()->sole()->amount_minor)->toBe(15000);
})->with('debt screens');

it('shows a card in use, one that grows, and what is paid off', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 50000, purchases: 200000), percent: '18');
    PersonalHome::debt($this->sam, 'Bensinkort', DebtKind::Card, 120000, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full), percent: '0');
    PersonalHome::debt($this->sam, 'Cykeln', DebtKind::Instalment, 0, percent: '0');
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit('/personal/debts'), $width);
    $page->click('[data-testid="paid-off"] summary');
    debtsShot($page, 'cards', $width, $locale);

    expect(debtsText($page, '[data-testid="in-use"]'))->toContain('Bensinkort', $sv ? 'som används löpande' : 'used on and on')
        ->and(debtsText($page, '[data-debt="Bensinkort"] [data-testid="debt-outcome"]'))->toBe($sv ? 'används löpande' : 'used on and on')
        ->and(debtsText($page, '[data-debt="Kreditkort"] [data-testid="debt-warning"]'))->toContain($sv ? 'fakturan växer' : 'the bill grows')
        ->and(debtsText($page, '[data-testid="paid-off"]'))->toContain($sv ? 'Slutbetalda (1)' : 'Paid off (1)', 'Cykeln')
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    // Another way of paying is part of the try for a card.
    $page->click('[data-debt="Kreditkort"] a');
    waitForDebts($page, "document.querySelector('#try-way')");
    chooseDebt($page, '#try-way', $sv ? 'Hela fakturan' : 'The whole bill');
    waitForDebts($page, "document.querySelector('[data-testid=\"difference\"]')");
    debtsShot($page, 'card-try', $width, $locale);

    expect(debtsText($page, '[data-testid="difference"]'))->toContain($sv ? 'Om 12 månader: en faktura på' : 'In 12 months: a bill of')
        ->and(debtsText($page, '[data-testid="tried-outcome"]'))->toBe($sv ? 'Fakturan stannar på 2 000,00 kr' : 'The bill settles at SEK 2,000.00')
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    $page->click('[data-testid="use"]');
    waitForDebtsText($page, '[data-testid="paying"]', $sv ? 'Hela fakturan' : 'All of the bill');
    expect($card->plans()->sole()->way)->toBe(PaymentWay::Full);
})->with('debt screens');

it('ends a card, takes it up again, and deletes a debt added by mistake', function (int $width): void {
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 0, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full), percent: '18');
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit("/personal/debts/{$card->id}"), $width);
    debtsShot($page, 'card-nothing-owed', $width);
    // No curve and no hundreds of rows of nothing.
    expect(debtsText($page, '[data-testid="nothing-owed"]'))->toContain('Skriv in nästa faktura')
        ->and($page->script("document.querySelectorAll('[data-testid=\"debt-curve\"], [data-testid=\"debt-months\"], [data-testid=\"try\"]').length"))->toBe(0);

    $page->click('[data-testid="end-card"]');
    waitForDebts($page, "document.querySelector('#end-from')");
    expect($page->script("document.querySelector('#end-from').value"))->toBe('2027-01');
    debtsShot($page, 'end-card', $width);
    saveDebt($page, 'save-end');
    // It is used until then.
    waitForDebts($page, "document.querySelector('[data-testid=\"ends\"]') && document.activeElement.tagName === 'H1'");
    debtsShot($page, 'card-ends', $width);
    expect(debtsText($page, '[data-testid="ends"]'))->toBe('Kortet är avslutat från januari 2027. Fram till dess räknas det som vanligt.')
        ->and($page->script("document.querySelectorAll('[data-testid=\"over\"], [data-testid=\"owes\"]').length"))->toBe(0)
        ->and($page->script("document.querySelectorAll('[data-testid=\"new-balance\"], [data-testid=\"paying\"]').length"))->toBe(2);

    $this->travelTo('2027-01-17 10:00:00');
    $page = debtsPage(visit("/personal/debts/{$card->id}"), $width);
    debtsShot($page, 'card-ended', $width);
    expect(debtsText($page, '[data-testid="over"]'))->toContain('Kortet är avslutat från januari 2027')
        ->and($page->script("document.querySelectorAll('[data-testid=\"new-balance\"], [data-testid=\"paying\"], [data-testid=\"new-plans\"]').length"))->toBe(0);

    $page->click('[data-testid="resume-card"]');
    waitForDebts($page, "document.querySelector('[data-testid=\"end-card\"]') && document.activeElement.tagName === 'H1'");
    expect($card->refresh()->ended_from)->toBeNull();

    $page->click('[data-testid="delete-debt"]');
    waitForDebts($page, "document.querySelector('[data-testid=\"confirm-delete\"]')");
    expect(debtsText($page, '[role="dialog"]'))->toContain('En betalning som den ersatte kommer inte tillbaka.');
    $page->click('[data-testid="confirm-delete"]');
    waitForDebts($page, "document.querySelector('[data-testid=\"no-debts\"]') && document.activeElement.tagName === 'H1'");
    expect(PersonalDebt::query()->count())->toBe(0);
})->with([375, 1280]);

it('warns of an ended card that still owes, and says what to do', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 0, way: PaymentWay::Full));
    $months = resolve(PersonalMonthEditor::class);
    $line = $months->open($this->sam, PersonalHome::month('2026-12'))->lines()->sole();
    resolve(DebtEditor::class)->end($card, PersonalHome::month('2027-01'));
    $months->setLine($line, Money::of(600000, 'SEK'), null);
    $this->travelTo('2027-02-17 10:00:00');
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit('/personal/debts'), $width);
    debtsShot($page, 'card-owes-list', $width, $locale);

    expect(debtsText($page, '[data-testid="debt-warning"]'))->toBe($sv ? 'Avslutat från januari 2027, men 4 000,00 kr är kvar att betala' : 'Ended from January 2027, but SEK 4,000.00 is still owed')
        ->and(debtsText($page, '[data-figure="debt-free"]'))->toContain('–', $sv ? 'Avslutat kort med något kvar att betala: Kreditkort' : 'Ended card with something still owed: Kreditkort')
        // It has no payments left, so nothing is said of them.
        ->and(debtsText($page))->not->toContain($sv ? 'Blir aldrig betald' : 'Never paid off')
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    $page->click('[data-debt="Kreditkort"] a');
    waitForDebts($page, "document.querySelector('[data-testid=\"owes\"]')");
    debtsShot($page, 'card-owes', $width, $locale);

    expect(debtsText($page, '[data-testid="left"]'))->toBe($sv ? '4 000,00 kr' : 'SEK 4,000.00')
        ->and(debtsText($page, '[data-testid="owes"]'))->toBe($sv
            ? 'Kortet är avslutat från januari 2027, men något är kvar att betala. Skriv in ett nytt saldo om det inte stämmer, eller ta upp kortet igen så att resten räknas med.'
            : 'The card is ended from January 2027, but something is still owed. Enter a new balance if that is wrong, or take the card up again to count the rest.')
        // Not finished, and nothing that says it is being paid.
        ->and($page->script("document.querySelectorAll('[data-testid=\"over\"], [data-testid=\"paying\"]').length"))->toBe(0)
        ->and($page->script("document.querySelectorAll('[data-testid=\"new-balance\"], [data-testid=\"resume-card\"]').length"))->toBe(2)
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    // The bill was 6 000 after all: the month suggested is the last the card has.
    $page->click('[data-testid="new-balance"]');
    waitForDebts($page, "document.querySelector('#balance-month')");
    expect($page->script("document.querySelector('#balance-month').value"))->toBe('2026-12');
    $page->type('#balance-amount', '6000');
    saveDebt($page, 'save-balance');
    waitForDebts($page, "document.querySelector('[data-testid=\"over\"]') && !document.querySelector('[data-testid=\"owes\"]')");
})->with('debt screens');

it('takes the suggested interest away with the kind that had it', function (): void {
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit('/personal/debts'));
    $percent = "document.querySelector('#debt-percent')?.value";
    $page->click('[data-testid="add-debt"]');
    $page->click('[data-testid="kind-card"]');
    waitForDebts($page, "{$percent} === ''");

    // Through the kinds with the arrow keys: student, instalment, other.
    $page->keys('[data-testid="kind-card"]', 'ArrowDown');
    $page->keys('[data-testid="kind-student"]', 'ArrowDown');
    waitForDebts($page, "{$percent} === '0'");
    $page->keys('[data-testid="kind-instalment"]', 'ArrowDown');
    waitForDebts($page, "document.querySelector('[data-testid=\"kind-loan\"]').checked && document.querySelector('#debt-plan-interval')");
    expect($page->script($percent))->toBe('');

    // What someone typed stays, also when it is the same.
    $page->click('[data-testid="kind-instalment"]');
    waitForDebts($page, "{$percent} === '0'");
    $page->fill('#debt-percent', '');
    $page->type('#debt-percent', '0');
    $page->click('[data-testid="kind-loan"]');
    waitForDebts($page, "document.querySelector('#debt-plan-interval')");
    expect($page->script($percent))->toBe('0');
});

it('forgets a try when the debt is changed', function (int $width): void {
    $debt = PersonalHome::debt($this->sam, from: '2026-11');
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);
    $paths = "document.querySelectorAll('[data-testid=\"debt-curve\"] svg path').length";
    waitForDebts($page, "{$paths} > 0");
    $page->type('#try-amount', '1500');
    waitForDebtsText($page, '[data-testid="debt-curve"]', 'Det du provar');

    $page->click('[data-testid="new-balance"]');
    waitForDebts($page, "document.querySelector('#balance-amount')");
    $page->type('#balance-amount', '0');
    saveDebt($page, 'save-balance');
    waitForDebts($page, "document.querySelector('[data-testid=\"over\"]')");

    $page->click('[data-testid="debt-balances"] li:first-child button');
    waitForDebts($page, "document.querySelector('[data-testid=\"confirm-delete\"]')");
    $page->click('[data-testid="confirm-delete"]');
    waitForDebts($page, "document.querySelector('#try-amount') && {$paths} > 0");
    debtsShot($page, 'try-forgotten', $width);

    expect(debtsText($page, '[data-testid="debt-curve"]'))->not->toContain('Det du provar')
        ->and($page->script("document.querySelector('[data-testid=\"debt-curve\"]').textContent"))->not->toContain('Det du provar')
        ->and($page->script("document.querySelector('#try-amount').value"))->toBe('');
})->with([375, 1280]);

it('says of a straight amortisation what comes on top', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::debt($this->sam, plan: PersonalHome::plan(way: PaymentWay::Straight));
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);
    $page->type('#try-amount', '1500');
    waitForDebts($page, "document.querySelector('[data-testid=\"use\"]')");
    debtsShot($page, 'try-straight', $width, $locale);

    expect(debtsText($page, '[data-testid="use"]'))->toBe($sv ? 'Använd 1 500,00 kr/mån plus ränta och avgift' : 'Use SEK 1,500.00 a month plus interest and fee')
        ->and($page->script("document.querySelector('[data-testid=\"announcement\"]').textContent.replace(/\\s+/g, ' ')"))->toContain($sv ? '1 500,00 kr/mån plus ränta och avgift' : 'SEK 1,500.00 a month plus interest and fee')
        ->and($page->script(DEBTS_FIT))->toBeTrue();
})->with('debt screens');

it('tries a payment on what is in force in the chosen month', function (Closure $make, string $from, string $due, int $purchases): void {
    $debt = $make($this->sam);
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"));
    $page->fill('#try-from', $from);
    $page->type('#try-amount', '3000');
    waitForDebts($page, "document.querySelector('[data-testid=\"use\"]') && !document.querySelector('[data-testid=\"use\"]').disabled");
    $page->click('[data-testid="use"]');
    waitForDebts($page, "document.querySelector('#try-amount')?.value === '' && !document.querySelector('[data-testid=\"tried\"]')");

    $used = $debt->plans()->where('amount_minor', 300000)->sole();
    expect([$used->due_from->format('Y-m'), $used->purchases_minor])->toBe([$due, $purchases]);
})->with([
    'a loan with other months from June' => [function (User $sam): PersonalDebt {
        $loan = PersonalHome::debt($sam, 'Studielån', DebtKind::Student, 10000000, plan: PersonalHome::plan(minor: 250000, interval: PaymentInterval::Quarter, dueFrom: '2027-02'), percent: '1.981');
        resolve(DebtEditor::class)->setPlan($loan, PersonalHome::plan('2027-06', 250000, PaymentInterval::Quarter, '2027-06'), replaceLater: false);

        return $loan;
    }, '2027-07', '2027-09', 0],
    'a card with new purchases from March' => [function (User $sam): PersonalDebt {
        $card = PersonalHome::debt($sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 50000), percent: '18');
        resolve(DebtEditor::class)->setPlan($card, PersonalHome::plan('2027-03', 50000, purchases: 200000), replaceLater: false);

        return $card;
    }, '2027-04', '2027-04', 200000],
]);

it('suggests the interest in force in the chosen month, and says that later ones remain', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::debt($this->sam);
    resolve(DebtEditor::class)->setRate($debt, new DebtRate(PersonalHome::month('2027-06'), '9.5', 2500));
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);
    $page->click('[data-testid="new-rates"]');
    waitForDebts($page, "document.querySelector('#rate-percent')");
    $values = "['percent', 'fee'].map((field) => document.querySelector('#rate-' + field).value)";
    debtsShot($page, 'rate-later', $width, $locale);

    expect($page->script($values))->toBe(['12', '0.00'])
        ->and(debtsText($page, '[data-testid="later-rates"]'))->toBe($sv ? 'Du har också lagt in ränta från: juni 2027. Den ligger kvar och tar över då.' : 'You have also entered interest from: June 2027. It stays, and takes over then.')
        ->and($page->script(DEBT_DIALOG_FITS))->toBeTrue();

    $page->fill('#rate-from', '2027-07');
    waitForDebts($page, "!document.querySelector('[data-testid=\"later-rates\"]')");
    expect($page->script($values))->toBe([$sv ? '9,5' : '9.5', '25.00']);

    // What is typed stays.
    $page->fill('#rate-percent', '8');
    $page->fill('#rate-from', '2027-01');
    waitForDebts($page, "document.querySelector('[data-testid=\"later-rates\"]')");
    expect($page->script($values))->toBe(['8', '0.00']);
})->with('debt screens');

it('says that the last payment is made, with nothing empty beside it', function (int $width, string $locale, DebtKind $kind): void {
    $sv = $locale === 'sv';
    $isCard = $kind === DebtKind::Card;
    // 1 000 is left, with 10 in interest on the loan: all of it is paid this month.
    $debt = PersonalHome::debt($this->sam, 'Sista', $kind, 100000, plan: $isCard ? PersonalHome::plan(minor: 0, way: PaymentWay::Full) : PersonalHome::plan(minor: 200000));
    $months = resolve(PersonalMonthEditor::class);
    $line = $months->open($this->sam, PersonalHome::month('2026-12'))->lines()->sole();

    if ($isCard) {
        resolve(DebtEditor::class)->end($debt, PersonalHome::month('2027-01'));
    }

    $months->setLine($line, Money::of($isCard ? 100000 : 101000, 'SEK'), null);
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);
    debtsShot($page, 'last-payment-'.$kind->value, $width, $locale);

    expect($page->script("document.querySelectorAll('[data-testid=\"debt-curve\"]').length"))->toBe(0)
        ->and(debtsText($page))->not->toContain($sv ? 'Kvar efter varje månad' : 'Left after each month')
        // Nothing more is paid, so nothing is said of what is paid each month or could be.
        ->and($page->script("document.querySelectorAll('[data-testid=\"try-panel\"], [data-testid=\"nothing-owed\"], [data-testid=\"over\"], [data-testid=\"new-plans\"], [data-testid=\"new-rates\"]').length"))->toBe(0)
        ->and(debtsText($page, '[data-testid="last-paid"]'))->toBe(match (true) {
            $isCard => $sv ? 'Den sista betalningen är gjord' : 'The last payment is made',
            $sv => 'Den sista betalningen är gjord Om något ändå är kvar att betala, skriv in det som ett nytt saldo.',
            default => 'The last payment is made If something is owed after all, enter it as a new balance.',
        })
        ->and($page->script("document.querySelectorAll('[data-testid=\"ends\"]').length"))->toBe($isCard ? 1 : 0)
        ->and($page->script("document.querySelectorAll('[data-debt-month]').length"))->toBe(1)
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    // This month is paid, so a new balance is that of the next; an ended card has none.
    $page->click('[data-testid="new-balance"]');
    waitForDebts($page, "document.querySelector('#balance-month')");
    expect($page->script("document.querySelector('#balance-month').value"))->toBe($isCard ? '2026-12' : '2027-01');
})->with('debt screens')->with([DebtKind::Loan, DebtKind::Student, DebtKind::Instalment, DebtKind::Card]);

it('does not say that the last payment is made on a debt too large to go on with', function (int $width): void {
    // The greatest amount there is, with a month's interest on top and next to nothing paid.
    $debt = PersonalHome::debt($this->sam, 'Störst', balance: LineConverter::MAX_BASE_MINOR);
    $months = resolve(PersonalMonthEditor::class);
    $months->setLine($months->open($this->sam, PersonalHome::month('2026-12'))->lines()->sole(), Money::of(1, 'SEK'), null);
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);
    debtsShot($page, 'too-large', $width);

    expect(debtsText($page))->not->toContain('Den sista betalningen är gjord')
        ->and(debtsText($page, '[data-testid="outcome"]'))->toContain('Blir aldrig betald')
        // There is no month to count from, so nothing to try or draw.
        ->and($page->script("document.querySelectorAll('[data-testid=\"try\"], [data-testid=\"debt-curve\"]').length"))->toBe(0)
        ->and($page->script(DEBTS_FIT))->toBeTrue();
})->with([375, 1280]);

it('says that a curve ends before the debt does', function (int $width): void {
    // Paid off after some 79 years.
    $debt = PersonalHome::debt($this->sam, 'Huslån', balance: 60000000, plan: PersonalHome::plan(minor: 255000), percent: '5');
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);
    waitForDebts($page, "document.querySelector('[data-testid=\"debt-curve\"] svg path')");
    debtsShot($page, 'long-curve', $width);

    expect(debtsText($page, '[data-testid="outcome"]'))->toContain('Klart')
        ->and(debtsText($page, '[data-testid="debt-curve"]'))->toContain('En skuld som tar väldigt lång tid att betala visas till november 2076 och fortsätter efter det.');
})->with([375, 1280]);

it('has the new name in the path at the top', function (): void {
    $debt = PersonalHome::debt($this->sam);
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), 1280);
    $page->click('[data-testid="edit-debt"]');
    waitForDebts($page, "document.querySelector('#debt-name')");
    $page->fill('#debt-name', 'Köket');
    saveDebt($page, 'save-debt');
    waitForDebtsText($page, 'h1', 'Köket');

    expect(debtsText($page, '[data-slot="breadcrumb-page"]'))->toBe('Köket');
});

it('changes the interest and the payment of a quarterly loan, and keeps its months', function (int $width): void {
    $debt = PersonalHome::debt($this->sam, 'Studielån', DebtKind::Student, 10000000, plan: PersonalHome::plan(minor: 250000, interval: PaymentInterval::Quarter, dueFrom: '2027-02'), percent: '1.981');
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);

    $page->click('[data-testid="new-rates"]');
    waitForDebts($page, "document.querySelector('#rate-percent')");
    $page->fill('#rate-percent', '2,1');
    $page->fill('#rate-from', '2027-01');
    debtsShot($page, 'rate', $width);
    saveDebt($page, 'save-rate');
    waitForDebtsText($page, '[data-testid="debt-rates"]', '2,1 %');

    $page->click('[data-testid="new-plans"]');
    waitForDebts($page, "document.querySelector('#plan-due')");
    expect($page->script("document.querySelector('#plan-due').value"))->toBe('2027-02');
    $page->fill('#plan-from', '2027-03');
    waitForDebts($page, "document.querySelector('#plan-due').value === '2027-05'");
    $page->fill('#plan-amount', '3000');
    debtsShot($page, 'plan', $width);
    expect($page->script(DEBT_DIALOG_FITS))->toBeTrue();
    saveDebt($page, 'save-plan');
    waitForDebtsText($page, '[data-testid="debt-plans"]', '3 000,00 kr/kvartal');
    debtsShot($page, 'quarterly', $width);

    expect($debt->plans()->reorder('valid_from', 'desc')->firstOrFail()->due_from->format('Y-m'))->toBe('2027-05');

    // What was entered by mistake goes again, and the focus stays by its list.
    $page->click('[data-testid="debt-plans"] li button');
    waitForDebts($page, "document.querySelector('[data-testid=\"confirm-delete\"]')");
    $page->click('[data-testid="confirm-delete"]');
    waitForDebts($page, "document.activeElement.id === 'debt-plans'");
    expect($debt->plans()->count())->toBe(1);
})->with([375, 1280]);

it('takes the bill of a card on the month, and an extra payment', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    PersonalHome::pay($this->sam, 3000000);
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 100000, '2026-11', PersonalHome::plan('2026-11', 0, way: PaymentWay::Full), '18');
    $loan = PersonalHome::debt($this->sam, 'Studielån', DebtKind::Student, 10000000, plan: PersonalHome::plan(minor: 250000, interval: PaymentInterval::Quarter, dueFrom: '2027-02'), percent: '1.981');
    PersonalHome::debt($this->sam);
    resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));

    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit('/personal/months'), $width);
    debtsShot($page, 'month', $width, $locale);

    expect(debtsText($page, '[data-line="Privatlån"] [data-testid="debt-left"]'))->toContain($sv ? 'kvar efter betalningen: 19 200,00 kr' : 'left after the payment: SEK 19,200.00')
        ->and($page->script("document.querySelector('[data-line=\"Privatlån\"] [data-testid=\"debt-link\"]').getAttribute('href')"))->toContain('/personal/debts/')
        // Nothing is said of what is left before the bill is known.
        ->and($page->script("document.querySelectorAll('[data-line=\"Kreditkort\"] [data-testid=\"debt-left\"]').length"))->toBe(0)
        ->and(debtsText($page, '[data-testid="without-bill"]'))->toContain('Kreditkort')
        ->and(debtsText($page, '[data-testid="without-purchases"]'))->toContain($sv ? 'räknat utan nya köp på Kreditkort' : 'counted without new purchases on Kreditkort')
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    $page->click('[data-line="Kreditkort"] [data-testid="new-bill"]');
    waitForDebts($page, "document.querySelector('#balance-amount')");
    expect($page->script("document.querySelector('#balance-month').value"))->toBe('2026-12');
    $page->type('#balance-amount', '2345');
    debtsShot($page, 'bill', $width, $locale);
    expect($page->script(DEBT_DIALOG_FITS))->toBeTrue();
    saveDebt($page, 'save-balance');
    waitForDebts($page, "!document.querySelector('[data-testid=\"new-bill\"]') && document.activeElement.tagName === 'H1'");
    expect(debtsText($page, '[data-line="Kreditkort"] [data-testid="line-amount"]'))->toContain($sv ? '2 345,00' : '2,345.00')
        ->and($card->balances()->count())->toBe(2);

    $page->click('[data-testid="add-extra"]');
    waitForDebts($page, "document.querySelector('#extra-amount')");
    $page->type('#extra-amount', '1000');
    debtsShot($page, 'extra', $width, $locale);
    expect(debtsText($page, '#extra-debt'))->toBe('Studielån')
        ->and($page->script(DEBT_DIALOG_FITS))->toBeTrue();
    saveDebt($page, 'save-extra');
    waitForDebts($page, "document.querySelector('[data-line=\"Studielån\"]') && !document.querySelector('[data-testid=\"add-extra\"]')");
    debtsShot($page, 'month-after', $width, $locale);
    expect(debtsText($page, '[data-line="Studielån"]'))->toContain($sv ? 'Extra betalning' : 'Extra payment')
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    // The line goes the same way as any other, and says what that means.
    $page->click('[data-line="Studielån"] [data-testid="edit-line"]');
    waitForDebts($page, "document.querySelector('[data-testid=\"delete-line\"]')");
    $page->click('[data-testid="delete-line"]');
    waitForDebts($page, "document.querySelector('[data-testid=\"confirm-delete\"]') && document.querySelectorAll('[role=\"dialog\"]').length === 1");
    expect(debtsText($page, '[role="dialog"]'))->toContain($sv ? 'Den extra betalningen försvinner' : 'The extra payment goes away');
    $page->click('[data-testid="confirm-delete"]');
    waitForDebts($page, "!document.querySelector('[data-line=\"Studielån\"]')");
    expect($loan->refresh()->exists)->toBeTrue();
})->with('debt screens');

it('sorts the lines of debts among the others', function (int $width): void {
    PersonalHome::pay($this->sam, 3000000);
    PersonalHome::payment($this->sam, 'Mobil', 30000);
    $loan = PersonalHome::debt($this->sam);
    // Some 507 is owed by the last bill, of which 500 is counted: not the bill of the month.
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 100000, '2026-11', PersonalHome::plan('2026-11', 50000), '18');
    resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));
    resolve(PersonalShares::class)->set($this->sam, $this->kim, ShareLevel::All);

    $sort = function (mixed $page, string $by): void {
        $page->click('[data-testid="sort-by"]');
        $page->click("[role=\"option\"]:has-text(\"{$by}\")");
        waitForDebts($page, "!document.querySelector('[role=\"option\"]')");
    };
    $order = fn (mixed $page): array => $page->script("[...document.querySelectorAll('[data-testid=\"lines-out\"] [data-line]')].map((row) => row.dataset.line)");
    // What belongs to a line, by its name: the end of its link, whether it says what is left, and whether it asks for a bill.
    $about = fn (mixed $page): array => $page->script(<<<'JS'
        Object.fromEntries([...document.querySelectorAll('[data-testid="lines-out"] [data-kind="line"]')].map((row) => [row.dataset.line, [
            row.querySelector('[data-testid="debt-link"]')?.getAttribute('href').split('/').at(-1) ?? null,
            row.querySelector('[data-testid="debt-left"]') !== null,
            row.innerText.includes('Ny faktura?'),
        ]]))
        JS);

    foreach ([[$this->sam, '/personal/months', true], [$this->kim, "/personal/shared/{$this->sam->id}/months", false]] as [$user, $path, $isOwn]) {
        debtsSignIn($this, $user);
        $page = debtsPage(visit($path), $width);
        $added = array_slice($order($page), 1);
        $expected = ['Mobil' => [null, false, false], 'Privatlån' => [$loan->id, true, false], 'Kreditkort' => [$card->id, false, $isOwn]];
        expect($about($page))->toEqualCanonicalizing($expected);

        $page->click('[data-testid="sort-direction"]');
        expect($order($page))->toBe(['Hushållet', ...array_reverse($added)]);

        $sort($page, 'Namn');
        expect($order($page))->toBe(['Hushållet', 'Kreditkort', 'Mobil', 'Privatlån']);

        $sort($page, 'Belopp');
        debtsShot($page, $isOwn ? 'month-sorted' : 'shared-month-sorted', $width);
        expect($order($page))->toBe(['Hushållet', 'Privatlån', 'Mobil', 'Kreditkort'])
            ->and($page->script(DEBTS_FIT))->toBeTrue();

        $page->click('[data-testid="sort-direction"]');
        expect($order($page))->toBe(['Hushållet', 'Mobil', 'Privatlån', 'Kreditkort']);

        foreach ($expected as $name => $what) {
            expect($about($page)[$name])->toBe($what);
        }

        if ($isOwn) {
            $page->click('[data-line="Privatlån"] [data-testid="edit-line"]');
            waitForDebtsText($page, '[role="dialog"]', 'Privatlån');
            $page->keys('[role="dialog"]', 'Escape');
            waitForDebts($page, "!document.querySelector('[role=\"dialog\"]')");
            $page->click('[data-line="Kreditkort"] [data-testid="new-bill"]');
            waitForDebtsText($page, '[role="dialog"]', 'Nytt saldo på Kreditkort');
        }
    }
})->with([375, 1280]);

it('sorts a card by its amount once the month is closed', function (int $width): void {
    PersonalHome::pay($this->sam, 3000000);
    PersonalHome::payment($this->sam, 'Mobil', 30000);
    PersonalHome::debt($this->sam);
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 100000, '2026-11', PersonalHome::plan('2026-11', 50000), '18');
    $months = resolve(PersonalMonthEditor::class);
    $months->close($months->open($this->sam, PersonalHome::month('2026-12')), true);

    resolve(PersonalShares::class)->set($this->sam, $this->kim, ShareLevel::All);
    $order = fn (mixed $page): array => $page->script("[...document.querySelectorAll('[data-testid=\"lines-out\"] [data-kind=\"line\"]')].map((row) => row.dataset.line)");

    foreach ([[$this->sam, '/personal/months/2026-12'], [$this->kim, "/personal/shared/{$this->sam->id}/months/2026-12"]] as [$user, $path]) {
        debtsSignIn($this, $user);
        $page = debtsPage(visit($path), $width);
        $page->click('[data-testid="sort-by"]');
        $page->click('[role="option"]:has-text("Belopp")');
        waitForDebts($page, "!document.querySelector('[role=\"option\"]')");
        expect($order($page))->toBe(['Privatlån', 'Kreditkort', 'Mobil']);

        $page->click('[data-testid="sort-direction"]');
        expect($order($page))->toBe(['Mobil', 'Kreditkort', 'Privatlån']);
    }
})->with([375, 1280]);

it('replaces a payment, so that nothing is counted twice', function (int $width): void {
    PersonalHome::payment($this->sam, 'Mobilavbetalning', 50000);
    PersonalHome::payment($this->sam, 'Musiktjänst', 1000, currency: 'EUR');
    resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));

    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit('/personal/debts'), $width);
    $page->click('[data-testid="add-debt"]');
    $page->click('[data-testid="kind-instalment"]');
    waitForDebts($page, "document.querySelector('#debt-replaces')");
    $page->click('#debt-replaces');
    // Only what is in the same currency can be picked.
    expect($page->script("[...document.querySelectorAll('[role=\"option\"]')].map((option) => option.innerText.trim())"))->toBe(['Nej', 'Mobilavbetalning']);
    $page->click('[role="option"]:has-text("Mobilavbetalning")');
    $page->type('#debt-name', 'Mobilen');
    $page->type('#debt-amount', '3000');
    $page->type('#debt-plan-amount', '500');
    debtsShot($page, 'replace', $width);
    saveDebt($page, 'save-debt');
    waitForDebts($page, "document.querySelector('[data-debt=\"Mobilen\"]')");

    expect(PersonalMonth::query()->sole()->lines()->pluck('name')->all())->toEqualCanonicalizing(['Mobilen', 'Musiktjänst'])
        ->and(PersonalPayment::query()->where('name', 'Mobilavbetalning')->sole()->last_month?->format('Y-m'))->toBe('2026-11');
})->with([375, 1280]);

it('keeps a payment that was picked to be replaced while the currency changes', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    PersonalHome::payment($this->sam, 'Mobilavbetalning', 50000);
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit('/personal/debts'), $width);
    $page->click('[data-testid="add-debt"]');
    $page->click('[data-testid="kind-instalment"]');
    waitForDebts($page, "document.querySelector('#debt-replaces')");
    chooseDebt($page, '#debt-replaces', 'Mobilavbetalning');
    $page->type('#debt-name', 'Mobilen')
        ->type('#debt-amount', '3000')
        ->type('#debt-plan-amount', '500')
        ->clear('#debt-currency')
        ->type('#debt-currency', 'EUR');
    waitForDebtsText($page, '[role="dialog"]', $sv ? 'Betalningen är i SEK och skulden i EUR.' : 'The payment is in SEK and the debt in EUR.');

    expect(debtsText($page, '#debt-replaces'))->toBe('Mobilavbetalning')
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    $page->click('[data-testid="save-debt"]')->wait(1);

    expect(PersonalDebt::query()->count())->toBe(0);

    // Without the payment the debt is saved as it is, and the payment stays.
    chooseDebt($page, '#debt-replaces', $sv ? 'Nej' : 'No');
    saveDebt($page, 'save-debt');

    expect(PersonalDebt::query()->sole()->currency)->toBe('EUR')
        ->and(PersonalPayment::query()->sole()->last_month)->toBeNull();
})->with('debt screens');

it('says nothing of the picked payment while the currency is half typed', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    PersonalHome::payment($this->sam, 'Mobilavbetalning', 5000, currency: 'EUR');
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit('/personal/debts'), $width);
    $page->click('[data-testid="add-debt"]');
    $page->click('[data-testid="kind-instalment"]');
    waitForDebts($page, "document.querySelector('#debt-currency')");
    $page->type('#debt-name', 'Mobilen')
        ->type('#debt-amount', '300')
        ->type('#debt-plan-amount', '50')
        ->clear('#debt-currency')
        ->type('#debt-currency', 'EUR');
    waitForDebts($page, "document.querySelector('#debt-replaces')");
    chooseDebt($page, '#debt-replaces', 'Mobilavbetalning');
    $page->clear('#debt-currency')->type('#debt-currency', 'EU')->wait(0.5);

    // The household's own currency is not what is meant.
    expect(debtsText($page, '[role="dialog"]'))->not->toContain($sv ? 'Betalningen är i EUR' : 'The payment is in EUR')
        ->and($page->script("document.querySelector('#debt-replaces').getAttribute('aria-invalid')"))->not->toBe('true');

    $page->click('[data-testid="save-debt"]');
    waitForDebtsText($page, '[role="dialog"]', $sv ? 'Ange en valutakod som SEK.' : 'Enter a currency code like SEK.');

    expect(PersonalDebt::query()->count())->toBe(0);

    $page->clear('#debt-currency')->type('#debt-currency', 'EUR');
    saveDebt($page, 'save-debt');

    expect(PersonalDebt::query()->sole()->currency)->toBe('EUR')
        ->and(PersonalPayment::query()->sole()->last_month?->format('Y-m'))->toBe('2026-11');
})->with('debt screens');

it('shows the debts of someone else without a way to change them', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::debt($this->sam, comment: 'Till köket');
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 100000, plan: PersonalHome::plan(minor: 15000), percent: '18');
    resolve(PersonalShares::class)->set($this->sam, $this->kim, ShareLevel::All);
    debtsSignIn($this, $this->kim, $locale);

    $page = debtsPage(visit("/personal/shared/{$this->sam->id}/debts"), $width);
    debtsShot($page, 'shared-list', $width, $locale);
    expect($page->script(DEBT_CONTROLS))->toBe(0)
        ->and($page->script(DEBTS_FIT))->toBeTrue()
        ->and(debtsText($page, 'h1'))->toBe('Sam');

    $page->click('[data-debt="Privatlån"] a');
    waitForDebts($page, "document.querySelector('[data-testid=\"debt-curve\"] svg path')");
    debtsShot($page, 'shared-debt', $width, $locale);
    expect(debtsText($page))->toContain('Till köket', $sv ? 'Klart oktober 2028' : 'Paid off in October 2028')
        ->and($page->script("document.querySelectorAll('[data-testid=\"try\"]').length"))->toBe(0)
        ->and($page->script("[...document.querySelectorAll('main input:not([name=\"history-period\"]), main form, main [data-testid^=\"new-\"], main [data-testid=\"edit-debt\"], main [data-testid=\"delete-debt\"]')].length"))->toBe(0)
        ->and($page->script(DEBTS_FIT))->toBeTrue()
        ->and($debt->plans()->count())->toBe(1);
})->with('debt screens');

it('has a dash where a rate is missing, and says why', function (int $width): void {
    PersonalHome::debt($this->sam, currency: 'EUR');
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit('/personal/debts'), $width);
    debtsShot($page, 'no-rate', $width);

    expect(debtsText($page, '[data-figure="left"]'))->toBe('Kvar att betala – Växelkurs saknas just nu.')
        ->and(debtsText($page, '[data-figure="debt-free"]'))->toContain('oktober 2028')
        ->and($page->script(DEBTS_FIT))->toBeTrue();
})->with([375, 1280]);

it('shows more months of a long debt inside its own box', function (int $width): void {
    $debt = PersonalHome::debt($this->sam, 'Huslån', balance: 60000000, plan: PersonalHome::plan(minor: 248000), percent: '5');
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);
    $rows = "document.querySelectorAll('[data-debt-month]').length";
    $before = $page->script($rows);
    $page->click('[data-testid="more-months"]');
    waitForDebts($page, "{$rows} > {$before}");

    expect($page->script(DEBTS_FIT))->toBeTrue()
        // On a wide screen the table has room for all of its columns.
        ->and($page->script(firstColumnStaysScript()))->toBe($width === 375 ? [] : ['no table is wider than its box']);
})->with([375, 1280]);

it('can be read in the dark', function (int $width): void {
    $debt = PersonalHome::debt($this->sam);
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit("/personal/debts/{$debt->id}")->inDarkMode(), $width);
    $page->type('#try-amount', '1500');
    waitForDebts($page, "document.querySelector('[data-testid=\"tried-outcome\"]')");
    debtsShot($page, 'dark', $width);

    expect($page->script("document.documentElement.classList.contains('dark')"))->toBeTrue();
})->with([375, 1280]);

/** The choices of what was paid, each with its amount, as they are read. */
function paidRows(mixed $page): array
{
    return $page->script("[...document.querySelectorAll('[data-testid=\"paid-choices\"] label')].map((row) => row.innerText.replace(/\\s+/g, ' ').trim())");
}

/** What is entered as paid on a debt in a month: the amount and the comment, or null without a line. */
function paidStored(PersonalDebt $debt, string $month = '2026-12'): ?array
{
    $line = PersonalMonthLine::query()->where('personal_debt_id', $debt->id)->whereRelation('month', 'month', $month.'-01')->first();

    return $line === null ? null : [$line->actual_minor, $line->note];
}

it('chooses in the list what was paid, with an own amount that is wrong first', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::debt($this->sam, 'Billånet', balance: 1200000);
    resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit('/personal/debts'), $width);
    debtsShot($page, 'paid-button', $width, $locale);
    expect(debtsText($page, '[data-testid="pay-debt"]'))->toBe($sv ? 'Betalt i december' : 'What was paid in December')
        ->and($page->script("document.querySelector('[data-testid=\"pay-debt\"]').getAttribute('aria-label')"))->toContain('Billånet')
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    // The button is above the link that covers the row, and the rest of the row still leads to the debt.
    $page->click('[data-testid="pay-debt"]');
    waitForDebtsText($page, '[role="dialog"]', 'Billånet');
    expect($page->script('location.pathname'))->toBe('/personal/debts')
        ->and(paidRows($page))->toBe($sv
            ? ['Som planerat 1 000,00 kr', 'Hela skulden 12 120,00 kr', 'Inget 0,00 kr', 'Annat belopp']
            : ['As planned SEK 1,000.00', 'The whole debt SEK 12,120.00', 'No payment SEK 0.00', 'Another amount'])
        ->and($page->script("document.querySelector('[data-testid=\"paid-planned\"]').checked"))->toBeTrue()
        ->and(debtsText($page, '[data-testid="paid-left"]'))->toBe($sv ? 'Kvar efter betalningen: 11 120,00 kr' : 'Left after the payment: SEK 11,120.00')
        ->and($page->script("document.querySelectorAll('#paid-month, [data-testid=\"clear-paid\"], [data-testid=\"delete-line\"]').length"))->toBe(0)
        ->and($page->script(DEBT_DIALOG_FITS))->toBeTrue();
    debtsShot($page, 'paid', $width, $locale);

    $page->click('[data-testid="paid-own"]');
    $page->type('#paid-amount', '12,345');
    $page->type('#paid-note', 'Halva');
    $page->click('[data-testid="save-paid"]');
    waitForDebts($page, "document.querySelector('#paid-amount').getAttribute('aria-invalid') === 'true'");
    debtsShot($page, 'paid-error', $width, $locale);
    expect($page->script("[document.querySelector('#paid-amount').value, document.querySelector('#paid-note').value]"))->toBe(['12,345', 'Halva'])
        ->and(debtsText($page, '#paid-amount-error'))->toContain($sv ? 'Ange ett belopp' : 'Enter an amount')
        ->and(debtsText($page, '[data-testid="paid-left"]'))->toBe('')
        ->and($page->script(DEBT_DIALOG_FITS))->toBeTrue()
        // Nothing is stored by choosing, nor by what cannot be read.
        ->and(paidStored($debt))->toBe([null, null]);

    // An error of the server keeps what is typed too.
    $page->fill('#paid-amount', '99999999999');
    $page->click('[data-testid="save-paid"]');
    waitForDebts($page, "!['', ".json_encode($sv ? 'Ange ett belopp som 12 500 eller 12500,50, med högst så många decimaler som valutan har.' : 'Enter an amount like 12 500 or 12500,50, with at most the decimals the currency has.')."].includes(document.querySelector('#paid-amount-error')?.innerText.trim() ?? '')");
    expect($page->script("[document.querySelector('#paid-amount').value, document.querySelector('#paid-note').value, document.querySelector('[data-testid=\"paid-own\"]').checked]"))->toBe(['99999999999', 'Halva', true]);

    $page->fill('#paid-amount', '500');
    expect(debtsText($page, '[data-testid="paid-left"]'))->toContain($sv ? '11 620,00 kr' : 'SEK 11,620.00');
    saveDebt($page, 'save-paid');
    waitForDebtsText($page, '[data-debt="Billånet"]', $sv ? 'kvar 11 620,00 kr' : 'SEK 11,620.00 left');
    expect(paidStored($debt))->toBe([50000, 'Halva']);

    // It is chosen from the start now, and can be taken away.
    $page->click('[data-testid="pay-debt"]');
    waitForDebts($page, "document.querySelector('#paid-amount')");
    debtsShot($page, 'paid-entered', $width, $locale);
    expect($page->script("[document.querySelector('[data-testid=\"paid-own\"]').checked, document.querySelector('#paid-amount').value, document.querySelector('#paid-note').value]"))->toBe([true, '500.00', 'Halva'])
        ->and(debtsText($page, '[data-testid="clear-paid"]'))->toBe($sv ? 'Ta bort det angivna beloppet' : 'Take away the amount entered');
    saveDebt($page, 'clear-paid');
    waitForDebtsText($page, '[data-debt="Billånet"]', $sv ? 'kvar 12 000,00 kr' : 'SEK 12,000.00 left');
    expect(paidStored($debt))->toBe([null, 'Halva']);
})->with('debt screens');

it('pays all of a debt from its page, and goes back to another month', function (int $width): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet', balance: 1200000);
    $months = resolve(PersonalMonthEditor::class);
    $months->open($this->sam, PersonalHome::month('2026-12'));
    $this->travelTo('2027-01-17 10:00:00');
    $months->open($this->sam, PersonalHome::month('2027-01'));
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);
    expect(debtsText($page, '[data-testid="pay-debt"]'))->toBe('Betalt i januari')
        ->and($page->script(DEBTS_FIT))->toBeTrue();
    debtsShot($page, 'paid-page', $width);

    $page->click('[data-testid="pay-debt"]');
    waitForDebts($page, "document.querySelector('#paid-month')");
    expect(debtsText($page, '#paid-month'))->toBe('januari 2027');
    chooseDebt($page, '#paid-month', 'december 2026');
    expect(paidRows($page)[1])->toBe('Hela skulden 12 120,00 kr');
    $page->click('[data-testid="paid-nothing"]');
    debtsShot($page, 'paid-month', $width);
    expect(debtsText($page, '[data-testid="paid-left"]'))->toBe('Kvar efter betalningen: 12 120,00 kr')
        ->and($page->script(DEBT_DIALOG_FITS))->toBeTrue();
    saveDebt($page, 'save-paid');
    waitForDebtsText($page, '[data-testid="left"]', '12 120,00 kr');
    expect(paidStored($debt))->toBe([0, null])
        ->and(paidStored($debt, '2027-01'))->toBe([null, null]);

    $page->click('[data-testid="pay-debt"]');
    waitForDebts($page, "document.querySelector('[data-testid=\"paid-all\"]')");
    $page->click('[data-testid="paid-all"]');
    expect(debtsText($page, '[data-testid="paid-left"]'))->toBe('Kvar efter betalningen: 0,00 kr');
    saveDebt($page, 'save-paid');
    waitForDebts($page, "document.querySelector('[data-testid=\"last-paid\"]')");
    // 12 120 and the interest on it, 121,20.
    expect(paidStored($debt, '2027-01'))->toBe([1224120, null])
        ->and($page->script(DEBTS_FIT))->toBeTrue();
})->with([375, 1280]);

it('keeps a comment that is typed when another month is chosen', function (int $width): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet', balance: 1200000);
    $months = resolve(PersonalMonthEditor::class);
    $december = $months->open($this->sam, PersonalHome::month('2026-12'));
    $months->payDebt($december, $debt, ['amount' => Money::of(100000, 'SEK'), 'note' => 'I december']);
    $this->travelTo('2027-01-17 10:00:00');
    $months->open($this->sam, PersonalHome::month('2027-01'));
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);
    $note = fn (): mixed => $page->script("document.querySelector('#paid-note').value");

    // The comment of a month goes with it.
    $page->click('[data-testid="pay-debt"]');
    waitForDebts($page, "document.querySelector('#paid-month')");
    chooseDebt($page, '#paid-month', 'december 2026');
    waitForDebts($page, "document.querySelector('#paid-note').value === 'I december'");
    chooseDebt($page, '#paid-month', 'januari 2027');
    waitForDebts($page, "document.querySelector('#paid-note').value === ''");

    // What is typed stays.
    $page->type('#paid-note', 'Skatteåterbäring');
    chooseDebt($page, '#paid-month', 'december 2026');
    expect($note())->toBe('Skatteåterbäring');
    $page->click('[data-testid="paid-nothing"]');
    saveDebt($page, 'save-paid');
    waitForDebtsText($page, '[data-testid="left"]', '12 120,00 kr');

    expect(paidStored($debt))->toBe([0, 'Skatteåterbäring'])
        ->and(paidStored($debt, '2027-01'))->toBe([null, null]);
})->with([375, 1280]);

it('chooses what was paid with the keyboard alone', function (int $width): void {
    $debt = PersonalHome::collected($this->sam, from: '2026-12');
    resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit('/personal/debts'), $width);

    $page->keys('[data-testid="pay-debt"]', 'Enter');
    waitForDebts($page, "document.activeElement?.dataset.testid === 'paid-planned'");
    expect(paidRows($page))->toBe(['Som planerat 1 800,00 kr', 'Lägsta beloppen 1 300,00 kr', 'Hela skulden 55 579,17 kr', 'Inget 0,00 kr', 'Annat belopp'])
        // A group with a name, for those who hear it.
        ->and($page->script("document.querySelector('[data-testid=\"paid-choices\"]').tagName"))->toBe('FIELDSET')
        ->and(debtsText($page, '[data-testid="paid-choices"] legend'))->toBe('Hur mycket betalade du?')
        ->and($page->script("document.querySelector('[data-testid=\"paid-left\"]').getAttribute('aria-live')"))->toBe('polite');
    debtsShot($page, 'paid-collected', $width);

    $page->keys('[data-testid="paid-planned"]', 'ArrowDown');
    waitForDebts($page, "document.activeElement?.dataset.testid === 'paid-lowest' && document.activeElement.checked");
    $page->keys('[data-testid="paid-lowest"]', 'Enter');
    waitForDebts($page, "!document.querySelector('[role=\"dialog\"]')");
    waitForDebts($page, "document.activeElement?.dataset.testid === 'pay-debt'");

    expect(paidStored($debt))->toBe([130000, null]);
})->with([375, 1280]);

it('says the whole bill of a card, and that the interest of a debt that is not due waits', function (int $width): void {
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 50000), percent: '18');
    $loan = PersonalHome::debt($this->sam, 'Billånet', balance: 1200000, plan: PersonalHome::plan('2026-12', 300000, PaymentInterval::Quarter, '2027-01'));
    resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit('/personal/debts')->inDarkMode(), $width);

    $page->click('[data-debt="Kreditkort"] [data-testid="pay-debt"]');
    waitForDebtsText($page, '[role="dialog"]', 'Kreditkort');
    $page->click('[data-testid="paid-all"]');
    debtsShot($page, 'paid-card-dark', $width);
    expect(paidRows($page))->toBe(['Som planerat 500,00 kr', 'Hela fakturan 10 000,00 kr', 'Inget 0,00 kr', 'Annat belopp'])
        ->and(debtsText($page, '[role="dialog"]'))->not->toContain('Räntan hittills');
    saveDebt($page, 'save-paid');

    $page->click('[data-debt="Billånet"] [data-testid="pay-debt"]');
    waitForDebtsText($page, '[role="dialog"]', 'Billånet');
    // Nothing is planned, so an own amount is the first choice and there is no plan to follow.
    expect(paidRows($page))->toBe(['Hela skulden 12 000,00 kr Räntan hittills betalas vid nästa betalning', 'Inget 0,00 kr', 'Annat belopp'])
        ->and($page->script("document.querySelector('[data-testid=\"paid-own\"]').checked"))->toBeTrue();
    $page->click('[data-testid="paid-all"]');
    debtsShot($page, 'paid-quarter-dark', $width);
    expect($page->script(DEBT_DIALOG_FITS))->toBeTrue();
    saveDebt($page, 'save-paid');
    waitForDebts($page, "!document.querySelector('[data-debt=\"Billånet\"]')?.innerText.replace(/\\s+/g, ' ').includes('12 000,00')");

    expect(paidStored($card))->toBe([1000000, null])
        ->and(paidStored($loan))->toBe([1200000, null]);
})->with([375, 1280]);

it('chooses what was paid in the month, with the comment and the way to take the line away', function (int $width): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet', balance: 1200000);
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 1000000, plan: PersonalHome::plan(minor: 50000), percent: '18');
    $quarter = PersonalHome::debt($this->sam, 'Lån A', balance: 600000, plan: PersonalHome::plan('2026-12', 300000, PaymentInterval::Quarter, '2027-01'));
    $months = resolve(PersonalMonthEditor::class);
    $month = $months->open($this->sam, PersonalHome::month('2026-12'));
    $months->addDebtPayment($month, $quarter, Money::of(100000, 'SEK'), 'Extra');
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit('/personal/months'), $width);

    $page->click('[data-line="Billånet"] [data-testid="edit-line"]');
    waitForDebts($page, "document.querySelector('[data-testid=\"paid-all\"]')");
    // The line of a payment that is due comes back by itself, so it cannot be taken away.
    expect($page->script("document.querySelectorAll('[data-testid=\"delete-line\"], #personal-actual').length"))->toBe(0);
    $page->click('[data-testid="paid-all"]');
    $page->type('#paid-note', 'Klart');
    debtsShot($page, 'paid-in-month', $width);
    expect($page->script(DEBT_DIALOG_FITS))->toBeTrue();
    saveDebt($page, 'save-paid');
    waitForDebtsText($page, '[data-line="Billånet"] [data-testid="line-amount"]', '12 120,00');
    expect(paidStored($debt))->toBe([1212000, 'Klart']);

    $page->click('[data-line="Kreditkort"] [data-testid="edit-line"]');
    waitForDebtsText($page, '[role="dialog"]', 'Hela fakturan');
    $page->keys('[role="dialog"]', 'Escape');
    waitForDebts($page, "!document.querySelector('[role=\"dialog\"]')");

    // Only the comment of an extra payment is changed, then the line goes.
    $page->click('[data-line="Lån A"] [data-testid="edit-line"]');
    waitForDebts($page, "document.querySelector('[data-testid=\"delete-line\"]')");
    $page->fill('#paid-note', 'Skatteåterbäring');
    debtsShot($page, 'paid-extra-in-month', $width);
    saveDebt($page, 'save-paid');
    waitForDebtsText($page, '[data-line="Lån A"]', 'Skatteåterbäring');
    expect(paidStored($quarter))->toBe([100000, 'Skatteåterbäring'])
        ->and(paidStored($card))->toBe([null, null]);
    $page->click('[data-line="Lån A"] [data-testid="edit-line"]');
    $page->click('[data-testid="delete-line"]');
    waitForDebts($page, "document.querySelector('[data-testid=\"confirm-delete\"]') && document.querySelectorAll('[role=\"dialog\"]').length === 1");
    $page->click('[data-testid="confirm-delete"]');
    waitForDebts($page, "!document.querySelector('[data-line=\"Lån A\"]')");
    expect(paidStored($quarter))->toBeNull();
})->with([375, 1280]);

it('says why nothing can be chosen, and shows a reader no way to', function (int $width): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet', balance: 1200000);
    resolve(PersonalShares::class)->set($this->sam, $this->kim, ShareLevel::All);
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit('/personal/debts'), $width);
    expect($page->script("document.querySelectorAll('[data-testid=\"pay-debt\"]').length"))->toBe(0);
    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);
    debtsShot($page, 'paid-not-opened', $width);
    expect(debtsText($page, '[data-testid="no-open-month"]'))->toBe('Månaden är inte öppnad. Gå till Min månad')
        ->and($page->script("document.querySelector('[data-testid=\"no-open-month\"] a').getAttribute('href')"))->toContain('/personal/months')
        ->and($page->script("document.querySelectorAll('[data-testid=\"pay-debt\"]').length"))->toBe(0)
        ->and($page->script(DEBTS_FIT))->toBeTrue();

    $months = resolve(PersonalMonthEditor::class);
    $months->close($months->open($this->sam, PersonalHome::month('2026-12')), true);

    $page = debtsPage(visit("/personal/debts/{$debt->id}"), $width);
    expect(debtsText($page, '[data-testid="no-open-month"]'))->toBe('Månaden är stängd. Öppna den igen för att ändra vad som betalades. Gå till Min månad');

    $months->reopen(PersonalMonth::query()->sole());
    debtsSignIn($this, $this->kim);

    foreach (['debts', "debts/{$debt->id}"] as $path) {
        $page = debtsPage(visit("/personal/shared/{$this->sam->id}/{$path}"), $width);
        expect($page->script("document.querySelectorAll('[data-testid=\"pay-debt\"], [data-testid=\"no-open-month\"]').length"))->toBe(0);
    }
})->with([375, 1280]);

it('says at the amount that nothing can be paid on a debt that is paid off or has moved', function (int $width, string $locale, bool $moves): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::debt($this->sam, 'Billånet', balance: 1200000);
    $months = resolve(PersonalMonthEditor::class);
    $december = $months->open($this->sam, PersonalHome::month('2026-12'));
    $this->travelTo('2027-01-17 10:00:00');
    $january = $months->open($this->sam, PersonalHome::month('2027-01'));
    $months->payDebt($january, $debt, ['note' => 'Fråga banken']);

    if ($moves) {
        PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], moves: [$debt]);
    } else {
        $months->payDebt($december, $debt, ['amount' => Money::of(1212000, 'SEK')]);
    }

    $refused = match (true) {
        $moves => $sv ? 'Skulden är flyttad till en annan' : 'The debt has been moved to another one',
        $sv => 'Skulden är redan slutbetald den här månaden',
        default => 'The debt is already paid off this month',
    };
    debtsSignIn($this, $this->sam, $locale);
    $page = debtsPage(visit('/personal/months/2027-01'), $width);

    $page->click('[data-line="Billånet"] [data-testid="edit-line"]');
    waitForDebts($page, "document.querySelector('#personal-actual')");
    expect(debtsText($page, '[role="dialog"]'))->toContain($sv
        ? 'Inget nytt belopp kan anges på skulden den här månaden. Utan kommentar försvinner raden.'
        : 'No new amount can be entered on the debt this month. Without a comment, the line goes away.');
    $page->type('#personal-actual', '500');
    $page->click('[data-testid="save-line"]');
    waitForDebts($page, "document.querySelector('#personal-actual').parentElement.innerText.includes('{$refused}')");
    debtsShot($page, $moves ? 'line-refused-moved' : 'line-refused', $width, $locale);
    // At the amount only, not once more at the top.
    expect($page->script("document.querySelectorAll('[role=\"dialog\"] [data-slot=\"alert\"]').length"))->toBe(0)
        ->and($page->script(DEBT_DIALOG_FITS))->toBeTrue();

    $page->clear('#personal-actual');
    $page->fill('#personal-note', 'Klart');
    saveDebt($page, 'save-line');
    waitForDebtsText($page, '[data-line="Billånet"]', 'Klart');
    expect($january->lines()->whereBelongsTo($debt, 'debt')->sole()->only(['actual_minor', 'note']))->toBe(['actual_minor' => null, 'note' => 'Klart']);
})->with('debt screens')->with(['paid off' => false, 'moved' => true]);

it('keeps a comment in the month from storing a payment', function (int $width): void {
    $debt = PersonalHome::debt($this->sam, 'Billånet', balance: 1200000);
    $quarter = PersonalHome::debt($this->sam, 'Lån A', balance: 600000, plan: PersonalHome::plan('2026-12', 300000, PaymentInterval::Quarter, '2026-12'));
    $months = resolve(PersonalMonthEditor::class);
    $months->open($this->sam, PersonalHome::month('2026-12'));
    $this->travelTo('2027-01-17 10:00:00');
    $months->open($this->sam, PersonalHome::month('2027-01'));
    debtsSignIn($this, $this->sam);
    $page = debtsPage(visit('/personal/months/2026-12'), $width);
    $edit = function (string $name) use ($page): void {
        $page->click("[data-line=\"{$name}\"] [data-testid=\"edit-line\"]");
        waitForDebts($page, "document.querySelector('[data-testid=\"paid-choices\"]')");
    };
    $chosen = fn (): ?string => $page->script("document.querySelector('[name=\"paid-choice\"]:checked')?.value ?? null");

    // Nothing is chosen and nothing is changed: it closes and stores nothing.
    $edit('Billånet');
    debtsShot($page, 'paid-unchosen', $width);
    expect($chosen())->toBeNull()
        ->and(debtsText($page, '[data-testid="paid-left"]'))->toBe('')
        ->and($page->script(DEBT_DIALOG_FITS))->toBeTrue();
    saveDebt($page, 'save-paid');
    expect(paidStored($debt))->toBe([null, null]);

    $edit('Billånet');
    $page->type('#paid-note', 'Fråga banken');
    saveDebt($page, 'save-paid');
    waitForDebtsText($page, '[data-line="Billånet"]', 'Fråga banken');
    expect(paidStored($debt))->toBe([null, 'Fråga banken']);

    // A choice with a comment stores both, and then the comment alone leaves the amount.
    $edit('Billånet');
    expect($chosen())->toBeNull();
    $page->click('[data-testid="paid-planned"]');
    expect(debtsText($page, '[data-testid="paid-left"]'))->toBe('Kvar efter betalningen: 11 120,00 kr');
    $page->fill('#paid-note', 'Betalt');
    saveDebt($page, 'save-paid');
    waitForDebtsText($page, '[data-line="Billånet"]', 'Betalt');
    expect(paidStored($debt))->toBe([100000, 'Betalt']);
    $edit('Billånet');
    expect($chosen())->toBe('planned');
    $page->fill('#paid-note', 'Betalt i tid');
    saveDebt($page, 'save-paid');
    waitForDebtsText($page, '[data-line="Billånet"]', 'Betalt i tid');
    expect(paidStored($debt))->toBe([100000, 'Betalt i tid']);

    // In a month without a line there is nothing to keep a comment on, so it asks for an amount rather than losing it.
    $edit('Lån A');
    chooseDebt($page, '#paid-month', 'januari 2027');
    $page->type('#paid-note', 'Extra');
    $page->click('[data-testid="save-paid"]');
    waitForDebtsText($page, '[role="dialog"]', 'Välj hur mycket du betalade.');
    debtsShot($page, 'paid-choose', $width);
    expect($page->script("document.querySelector('#paid-note').value"))->toBe('Extra')
        ->and(paidStored($quarter, '2027-01'))->toBeNull();
    $page->click('[data-testid="paid-all"]');
    saveDebt($page, 'save-paid');
    $page->script(waitUntilScript('document.activeElement !== document.body'));
    expect(paidStored($quarter, '2027-01')[1])->toBe('Extra');
})->with([375, 1280]);
