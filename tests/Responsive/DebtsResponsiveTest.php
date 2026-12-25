<?php

declare(strict_types=1);

use App\Models\User;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PaymentInterval;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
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

/** The buttons and fields in the page itself, besides those that only show more of it. */
const DEBT_CONTROLS = "[...document.querySelectorAll('main button:not([data-sidebar]):not([data-testid=\"more-months\"]), main input, main form')].length";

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
    expect(debtsText($page, '#debt-shared-help'))->toContain($sv ? 'ungefär vad du är skyldig' : 'roughly what you owe');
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
        ->and($page->script("document.querySelector('[data-testid=\"announcement\"]').textContent.replace(/\\s+/g, ' ')"))->toContain($sv ? 'klart februari 2028' : 'paid off in February 2028')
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
    waitForDebts($page, "document.querySelector('[role=\"dialog\"] [data-testid=\"api-action-alert\"]')");
    debtsShot($page, 'balance-refused', $width);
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

    expect(debtsText($page, '[data-testid="difference"]'))->toContain($sv ? 'Om 12 månader:' : 'In 12 months:')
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
    waitForDebts($page, "document.querySelector('[data-testid=\"over\"]') && document.activeElement.tagName === 'H1'");
    debtsShot($page, 'card-ended', $width);
    expect(debtsText($page, '[data-testid="over"]'))->toContain('Kortet är avslutat från januari 2027');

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
        ->and($page->script("[...document.querySelectorAll('main input, main form, main [data-testid^=\"new-\"], main [data-testid=\"edit-debt\"], main [data-testid=\"delete-debt\"]')].length"))->toBe(0)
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
