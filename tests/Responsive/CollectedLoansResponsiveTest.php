<?php

declare(strict_types=1);

use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Tests\Support\PersonalHome;

/*
 * The pages of loans that are paid together, on a phone and on a wide screen, in both languages. The figures are those of
 * the design: 40 000 at 14 % and 15 000 at 9 %, with 1 800 a month from January 2027.
 */

const LOANS_FIT = <<<'JS'
    (() => {
        const dialog = document.querySelector('[role="dialog"]');
        const box = dialog?.getBoundingClientRect();

        return document.documentElement.scrollWidth <= window.innerWidth
            && (!dialog || (box.left >= 0 && box.right <= window.innerWidth && dialog.scrollWidth <= dialog.clientWidth));
    })()
    JS;

dataset('loan screens', [
    'phone, Swedish' => [375, 'sv'],
    'phone, English' => [375, 'en'],
    'desktop, Swedish' => [1280, 'sv'],
    'desktop, English' => [1280, 'en'],
]);

beforeEach(function (): void {
    $this->travelTo('2027-01-10 10:00:00');
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 404)]);

    $this->home = PersonalHome::make();
    $this->sam = $this->home->sam;
    $this->kim = $this->home->kim;
});

function loansSignIn(mixed $test, User $user, string $locale): void
{
    User::query()->update(['locale' => $locale]);
    $test->actingAs($user->refresh())->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()]);
}

/** The page at a width, once it is drawn. */
function loansPage(mixed $visit, int $width): mixed
{
    $page = $visit->resize($width, 812)->assertNoSmoke();
    $page->script(pageRenderedScript());

    return $page;
}

/** The text of an element with ordinary spaces, or of the whole page. */
function loansText(mixed $page, string $selector = 'main'): string
{
    return (string) $page->script('(document.querySelector('.json_encode($selector, JSON_THROW_ON_ERROR).')?.innerText ?? "").replace(/\s+/g, " ").trim()');
}

function waitForLoans(mixed $page, string $condition): void
{
    $page->script(waitUntilScript($condition));
}

function waitForLoansText(mixed $page, string $selector, string $text): void
{
    waitForLoans($page, '(document.querySelector('.json_encode($selector, JSON_THROW_ON_ERROR).')?.innerText ?? "").replace(/\s+/g, " ").includes('.json_encode($text, JSON_THROW_ON_ERROR).')');
}

/** Opens a dialog and waits until it has a field. */
function openLoans(mixed $page, string $button, string $field): void
{
    $page->click("[data-testid=\"{$button}\"]");
    waitForLoans($page, 'document.querySelector('.json_encode($field, JSON_THROW_ON_ERROR).')');
}

/** Opens what can be done with a loan and chooses one of it. */
function loanAction(mixed $page, string $loan, string $action): void
{
    $page->click("[data-loan=\"{$loan}\"] [data-testid=\"loan-actions\"]");
    waitForLoans($page, "document.querySelector('[data-testid=\"{$action}\"]')");
    $page->click("[data-testid=\"{$action}\"]");
    waitForLoans($page, "document.querySelector('[role=\"dialog\"]')");
}

function chooseLoans(mixed $page, string $field, string $choice): void
{
    $page->click($field);
    $page->click("[role=\"option\"]:has-text(\"{$choice}\")");
    waitForLoans($page, "!document.querySelector('[role=\"option\"]')");
}

/** Sends what is typed in the dialog and waits until it is gone. */
function saveLoans(mixed $page, string $button): void
{
    $page->click("[data-testid=\"{$button}\"]");
    waitForLoans($page, "!document.querySelector('[role=\"dialog\"]')");
}

function loansShot(mixed $page, string $name, int $width, string $locale): void
{
    $page->script(waitUntilScript('document.getAnimations().every((animation) => animation.playState !== "running")'));
    // The curve moves without an animation the browser knows of.
    $page->script(waitUntilScript(<<<'JS'
        (() => {
            const drawn = [...document.querySelectorAll('[data-testid="debt-curve"] svg path')].map((path) => path.getAttribute('d')).join();

            if (window.loanCurve?.drawn !== drawn) {
                window.loanCurve = { drawn, since: performance.now() };
            }

            return drawn === '' || performance.now() - window.loanCurve.since > 700;
        })()
        JS));
    $page->screenshot(! $page->script("document.querySelector('[role=\"dialog\"]') !== null"), "loans-{$name}-{$width}-{$locale}");
}

it('adds two loans that are paid together, and warns when the payment is below what they want', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts'), $width);
    openLoans($page, 'add-debt', '[data-testid="kind-collected"]');

    expect(loansText($page, '[data-testid="kind-collected"]'))->toBe($sv ? 'Samlade lån Flera lån med en gemensam betalning' : 'Collected loans Several loans with one payment together');

    openLoans($page, 'kind-collected', '#collected-name');
    waitForLoans($page, "document.querySelectorAll('[role=\"dialog\"]').length === 1 && document.querySelector('[role=\"dialog\"]').contains(document.activeElement)");
    $page->type('#collected-name', 'Samlingslånet')
        ->type('#collected-loan-1-name', 'Lån A')
        ->type('#collected-loan-1-balance', '40 000')
        ->type('#collected-loan-1-percent', '14')
        ->type('#collected-loan-1-minimum', '900')
        ->click('[data-testid="another-loan"]');
    waitForLoans($page, "document.activeElement?.id === 'collected-loan-2-name'");
    $page->type('#collected-loan-2-name', 'Lån B')
        ->type('#collected-loan-2-balance', '15 000')
        ->type('#collected-loan-2-percent', '9')
        ->type('#collected-loan-2-minimum', '400')
        ->type('#collected-plan-amount', '1000');
    waitForLoansText($page, '[role="dialog"]', $sv ? 'Beloppet är lägre än lånens minsta belopp tillsammans, 1 300,00 kr.' : "The amount is lower than the loans' lowest amounts together, SEK 1,300.00.");
    loansShot($page, 'add', $width, $locale);

    expect($page->script(LOANS_FIT))->toBeTrue();

    $page->clear('#collected-plan-amount')->type('#collected-plan-amount', '1800');
    waitForLoans($page, "!document.querySelector('[data-testid=\"below-minimums\"]')");
    saveLoans($page, 'save-collected');
    waitForLoansText($page, 'main', 'Samlingslånet');

    expect(loansText($page, '[data-debt="Samlingslånet"]'))->toContain($sv ? 'kvar 55 000,00 kr' : 'SEK 55,000.00 left')
        ->and(loansText($page, '[data-debt="Samlingslånet"]'))->toContain($sv ? 'Samlade lån · 1 800,00 kr' : 'Collected loans · SEK 1,800.00')
        ->and($page->script(LOANS_FIT))->toBeTrue()
        ->and(PersonalDebt::query()->sole()->loans()->count())->toBe(2);
})->with('loan screens');

it('says what is wrong in the field it is about, and keeps what was typed', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts'), $width);
    openLoans($page, 'add-debt', '[data-testid="kind-collected"]');
    openLoans($page, 'kind-collected', '#collected-name');
    $page->type('#collected-name', 'Samlingslånet')
        ->type('#collected-loan-1-name', 'Lån A')
        ->type('#collected-loan-1-balance', '40 000')
        ->type('#collected-loan-1-percent', '14');
    chooseLoans($page, '#collected-plan-way', $sv ? 'Lånens minsta belopp' : 'The lowest amounts of the loans');

    expect($page->script("document.querySelector('#collected-plan-amount') === null"))->toBeTrue();

    $page->click('[data-testid="save-collected"]');
    waitForLoansText($page, '[role="dialog"]', $sv ? 'Ange lånets minsta belopp.' : 'Enter the lowest amount of the loan.');

    waitForLoans($page, "(({ top, bottom }) => top >= 0 && bottom <= window.innerHeight)(document.querySelector('#collected-loan-1-minimum').getBoundingClientRect())");

    expect($page->script("document.querySelector('[role=\"dialog\"] [aria-invalid=\"true\"]').id"))->toBe('collected-loan-1-minimum')
        ->and($page->value('#collected-loan-1-balance'))->toBe('40 000')
        ->and($page->script(LOANS_FIT))->toBeTrue()
        ->and(PersonalDebt::query()->count())->toBe(0);
})->with('loan screens');

it('shows the loans, what each gets and when it is done', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::collected($this->sam);
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);
    loansShot($page, 'debt', $width, $locale);
    $loan = loansText($page, '[data-loan="Lån A"]');

    expect(loansText($page, '[data-testid="left"]'))->toBe($sv ? '55 000,00 kr' : 'SEK 55,000.00')
        ->and(loansText($page, '[data-testid="paying"]'))->toBe($sv ? '1 800,00 kr/mån' : 'SEK 1,800.00 a month')
        ->and(loansText($page, '[data-testid="outcome"]'))->toContain($sv ? 'januari 2030' : 'January 2030')
        ->and($loan)->toContain($sv ? '1 400,00 kr' : 'SEK 1,400.00')
        ->and($loan)->toContain($sv ? '900,00 kr' : 'SEK 900.00')
        ->and($loan)->toContain($sv ? 'november 2029' : 'November 2029')
        ->and(loansText($page, '[data-testid="debt-loans"]'))->toContain($sv ? 'Fördelningen är beräknad.' : 'The division is calculated.')
        ->and($page->script(LOANS_FIT))->toBeTrue();

    // A month opens to show what each loan gets.
    $page->click('[data-debt-month="2027-01"] button');
    waitForLoans($page, "document.querySelector('[data-share=\"Lån B\"]')");

    expect(loansText($page, '[data-share="Lån A"]'))->toContain($sv ? '39 066,67 kr' : 'SEK 39,066.67')
        ->and(loansText($page, '[data-share="Lån B"]'))->toContain($sv ? '14 712,50 kr' : 'SEK 14,712.50')
        ->and($page->script("document.querySelector('[data-debt-month=\"2027-01\"] button').getAttribute('aria-expanded')"))->toBe('true')
        ->and($page->script(LOANS_FIT))->toBeTrue();
})->with('loan screens');

it('corrects one loan, and then all of them', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::collected($this->sam);
    [$first, $second] = $debt->loans()->orderBy('position')->pluck('id')->all();
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);
    openLoans($page, 'new-balance', "#loan-balance-{$first}");
    // The amounts are what there is to enter, so the first of them has the focus.
    waitForLoans($page, "document.activeElement?.id === 'loan-balance-{$first}'");
    loansShot($page, 'balances', $width, $locale);

    expect(loansText($page, '[data-balance="Lån A"]'))->toContain($sv ? 'prognos 40 000,00 kr' : 'forecast SEK 40,000.00')
        ->and($page->script(LOANS_FIT))->toBeTrue();

    // Nothing typed is nothing to save.
    $page->click('[data-testid="save-balances"]');
    waitForLoansText($page, '[role="dialog"]', $sv ? 'Ange saldot för minst ett lån.' : 'Enter the balance of at least one loan.');
    $page->type("#loan-balance-{$first}", '38 000');
    saveLoans($page, 'save-balances');
    waitForLoansText($page, '[data-testid="left"]', $sv ? '53 000,00' : '53,000.00');

    openLoans($page, 'new-balance', "#loan-balance-{$first}");
    $page->type("#loan-balance-{$first}", '37 000')->type("#loan-balance-{$second}", '14 000');
    saveLoans($page, 'save-balances');
    waitForLoansText($page, '[data-testid="left"]', $sv ? '51 000,00' : '51,000.00');

    expect(loansText($page, '[data-loan="Lån B"]'))->toContain($sv ? '14 000,00 kr' : 'SEK 14,000.00');
})->with('loan screens');

it('keeps the balances that were typed when they are refused', function (int $width, string $locale): void {
    $debt = PersonalHome::collected($this->sam);
    [$first, $second] = $debt->loans()->orderBy('position')->pluck('id')->all();
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);
    openLoans($page, 'new-balance', "#loan-balance-{$first}");
    $page->type("#loan-balance-{$first}", '38 000')
        ->type("#loan-balance-{$second}", '14 000')
        // Before the loans start.
        ->fill('#loan-balances-month', '2026-11')
        ->click('[data-testid="save-balances"]');
    waitForLoans($page, "document.querySelector('[role=\"dialog\"] [aria-invalid=\"true\"], [role=\"dialog\"] [role=\"alert\"]')");

    expect($page->value("#loan-balance-{$first}"))->toBe('38 000')
        ->and($page->value("#loan-balance-{$second}"))->toBe('14 000')
        ->and($page->script(LOANS_FIT))->toBeTrue()
        ->and(loansText($page, '[data-testid="left"]'))->toContain($locale === 'sv' ? '55 000,00' : '55,000.00');
})->with('loan screens');

it('clears a loan with 0 and brings it back', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::collected($this->sam);
    $second = $debt->loans()->where('name', 'Lån B')->sole()->id;
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);
    openLoans($page, 'new-balance', "#loan-balance-{$second}");
    $page->type("#loan-balance-{$second}", '0');
    saveLoans($page, 'save-balances');
    waitForLoansText($page, '[data-testid="cleared-loans"]', $sv ? 'Slutbetalda (1)' : 'Paid off (1)');

    // The one that is left gets the whole payment.
    expect(loansText($page, '[data-loan="Lån A"]'))->toContain($sv ? '1 800,00 kr' : 'SEK 1,800.00');

    openLoans($page, 'new-balance', '[data-testid="show-cleared"]');

    expect($page->script("document.querySelector('#loan-balance-{$second}') === null"))->toBeTrue();

    $page->click('[data-testid="show-cleared"]');
    waitForLoans($page, "document.activeElement?.id === 'loan-balance-{$second}'");
    $page->type("#loan-balance-{$second}", '5 000');
    saveLoans($page, 'save-balances');
    waitForLoansText($page, '[data-testid="left"]', $sv ? '45 000,00' : '45,000.00');

    expect($page->script("document.querySelector('[data-testid=\"cleared-loans\"]') === null"))->toBeTrue()
        ->and($page->script(LOANS_FIT))->toBeTrue();
})->with('loan screens');

it('tries another amount, and changes to the lowest amounts', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::collected($this->sam);
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);
    $page->type('#try-amount', '1000');
    waitForLoansText($page, '[data-testid="try"]', $sv ? 'Beloppet är lägre än lånens minsta belopp tillsammans, 1 300,00 kr.' : "The amount is lower than the loans' lowest amounts together, SEK 1,300.00.");
    $page->clear('#try-amount')->type('#try-amount', '2500');
    waitForLoansText($page, '[data-testid="tried"]', $sv ? 'februari 2029' : 'February 2029');

    expect(loansText($page, '[data-testid="difference"]'))->toContain($sv ? '3 953,55 kr' : 'SEK 3,953.55')
        ->and(loansText($page, '[data-testid="loan-differences"]'))->toContain($sv ? 'i stället för november 2029' : 'instead of November 2029')
        ->and($page->script(LOANS_FIT))->toBeTrue();
    loansShot($page, 'try', $width, $locale);

    chooseLoans($page, '#try-way', $sv ? 'Lånens minsta belopp' : 'The lowest amounts of the loans');
    waitForLoans($page, "!document.querySelector('#try-amount') && document.querySelector('[data-testid=\"tried\"]')?.getAttribute('aria-busy') === 'false'");
    waitForLoansText($page, '[data-testid="tried"]', $sv ? '19 390,10 kr' : 'SEK 19,390.10');
    $page->click('[data-testid="use"]');
    waitForLoansText($page, '[data-testid="paying"]', $sv ? 'Det minsta beloppet för varje lån' : 'The lowest amount of each loan');

    expect(loansText($page, '[data-testid="paying-now"]'))->toContain($sv ? 'Just nu 1 300,00 kr' : 'Right now SEK 1,300.00')
        ->and($debt->plans()->orderByDesc('id')->firstOrFail()->way)->toBe(PaymentWay::Minimum);
})->with('loan screens');

it('adds a loan, changes its interest and name, and deletes it', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::collected($this->sam);
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);
    openLoans($page, 'add-loan', '#new-loan-1-name');
    $page->type('#new-loan-1-name', 'Lån C')
        ->type('#new-loan-1-balance', '10 000')
        ->type('#new-loan-1-percent', '11')
        ->type('#new-loan-1-minimum', '600');
    waitForLoansText($page, '[data-testid="payment-stays"]', $sv ? '1 900,00 kr' : 'SEK 1,900.00');

    expect(loansText($page, '[data-testid="payment-stays"]'))->toContain($sv ? '1 800,00 kr' : 'SEK 1,800.00')
        ->and($page->script("document.querySelector('[data-testid=\"payment-stays\"] [data-testid=\"below-minimums\"]') !== null"))->toBeTrue()
        ->and($page->script(LOANS_FIT))->toBeTrue();
    loansShot($page, 'add-loan', $width, $locale);

    saveLoans($page, 'save-loans');
    waitForLoansText($page, '[data-testid="left"]', $sv ? '65 000,00' : '65,000.00');

    loanAction($page, 'Lån C', 'loan-terms');
    $page->clear('#terms-percent')->type('#terms-percent', '12,5');
    loansShot($page, 'terms', $width, $locale);

    expect($page->script(LOANS_FIT))->toBeTrue();

    saveLoans($page, 'save-terms');
    waitForLoansText($page, '[data-loan="Lån C"]', $sv ? '12,5' : '12.5');

    loanAction($page, 'Lån C', 'loan-rename');
    $page->clear('#loan-name')->type('#loan-name', 'Lån D');
    saveLoans($page, 'save-loan-name');
    waitForLoans($page, "document.querySelector('[data-loan=\"Lån D\"]')");

    loanAction($page, 'Lån D', 'loan-remove');

    expect(loansText($page, '[role="dialog"]'))->toContain('Lån D');

    $page->click('[data-testid="confirm-delete"]');
    waitForLoansText($page, '[data-testid="left"]', $sv ? '55 000,00' : '55,000.00');
    waitForLoans($page, "document.activeElement?.id === 'debt-loans'");
})->with('loan screens');

it('moves a debt in and undoes it', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $loan = PersonalHome::debt($this->sam);
    PersonalHome::debt($this->sam, 'Semestern', from: '2027-02');
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts'), $width);
    openLoans($page, 'add-debt', '[data-testid="kind-collected"]');
    openLoans($page, 'kind-collected', '#collected-name');
    $page->type('#collected-name', 'Samlingslånet')
        ->type('#collected-loan-1-name', 'Lån A')
        ->type('#collected-loan-1-balance', '19 000')
        ->type('#collected-loan-1-percent', '12')
        ->type('#collected-loan-1-minimum', '500')
        ->click('[data-testid="another-loan"]');
    $page->type('#collected-loan-2-name', 'Lån B')
        ->type('#collected-loan-2-balance', '15 000')
        ->type('#collected-loan-2-percent', '9')
        ->type('#collected-loan-2-minimum', '400')
        ->type('#collected-plan-amount', '1800');

    // One with a balance in February cannot move before March.
    expect($page->script("document.querySelector('[data-move=\"Semestern\"]').disabled"))->toBeTrue()
        ->and(loansText($page, '[data-testid="moves"]'))->toContain($sv ? 'Kan flyttas från mars 2027' : 'Can move from March 2027')
        ->and($page->script("document.querySelector('[data-testid=\"came-with-move\"]') === null"))->toBeTrue();

    $page->click('[data-move="Privatlån"]');
    waitForLoans($page, "document.querySelector('[data-testid=\"came-with-move\"]')");
    // Only the first of them came from it.
    $page->click('#collected-move-loan-2');
    loansShot($page, 'move', $width, $locale);

    expect($page->script(LOANS_FIT))->toBeTrue();

    saveLoans($page, 'save-collected');
    waitForLoansText($page, '[data-testid="paid-off"]', $sv ? 'Slutbetalda (1)' : 'Paid off (1)');
    $page->click('[data-testid="paid-off"] summary');
    waitForLoansText($page, '[data-debt="Privatlån"]', $sv ? 'Flyttad till Samlingslånet' : 'Moved to Samlingslånet');

    // The one that moved leads to where it went, and has nothing to change.
    loansSignIn($this, $this->sam, $locale);
    $moved = loansPage(visit('/personal/debts/'.$loan->id), $width);

    expect(loansText($moved, '[data-testid="over"]'))->toContain($sv ? 'Flyttad till Samlingslånet från januari 2027' : 'Moved to Samlingslånet from January 2027')
        ->and($moved->script("document.querySelector('[data-testid=\"edit-debt\"], [data-testid=\"new-balance\"], [data-testid=\"delete-debt\"], [data-testid=\"new-rates\"]') === null"))->toBeTrue()
        ->and($moved->script(LOANS_FIT))->toBeTrue();
    loansShot($moved, 'moved', $width, $locale);
    $moved->click('[data-testid="moved-to"]');
    waitForLoans($moved, "document.querySelector('[data-testid=\"undo-move\"]')");
    $moved->click('[data-testid="undo-move"]');
    waitForLoans($moved, "document.querySelector('[role=\"dialog\"]')");

    expect(loansText($moved, '[role="dialog"]'))->toContain($sv ? 'Det här kommer tillbaka som det var: Privatlån.' : 'This comes back as it was: Privatlån.')
        ->and(loansText($moved, '[role="dialog"]'))->toContain($sv ? 'med allt som är angivet om det: Lån A.' : 'with all that is entered about it: Lån A.');
    loansShot($moved, 'undo', $width, $locale);

    $moved->click('[data-testid="confirm-delete"]');
    waitForLoans($moved, "!document.querySelector('[data-loan=\"Lån A\"]') && document.activeElement?.id === 'debt-loans'");

    expect($loan->refresh()->isMoved())->toBeFalse()
        ->and($moved->script(LOANS_FIT))->toBeTrue();
})->with('loan screens');

it('says when more was paid than was owed', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan(balance: 100000, minimum: 90000)]);
    $month = resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2027-01'));
    resolve(PersonalMonthEditor::class)->setLine($month->lines()->sole(), Money::of(150000, 'SEK'), null);
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);

    expect(loansText($page, '[data-testid="overpaid"]'))->toBe($sv ? 'Betalt för mycket: 488,33 kr' : 'Paid too much: SEK 488.33')
        ->and($page->script(LOANS_FIT))->toBeTrue();
})->with('loan screens');

it('shows the loans to someone who sees the whole page, with nothing to change', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $moved = PersonalHome::debt($this->sam);
    $debt = PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true), PersonalHome::loan('Lån B', 1500000, '9', 40000)], moves: [$moved]);
    resolve(PersonalShares::class)->set($this->sam, $this->kim, ShareLevel::All);
    loansSignIn($this, $this->kim, $locale);
    $page = loansPage(visit("/personal/shared/{$this->sam->id}/debts/{$debt->id}"), $width);
    loansShot($page, 'shared', $width, $locale);

    expect(loansText($page, '[data-loan="Lån A"]'))->toContain($sv ? '1 400,00 kr' : 'SEK 1,400.00')
        ->and($page->script("document.querySelector('[data-testid=\"loan-actions\"], [data-testid=\"add-loan\"], [data-testid=\"new-balance\"], [data-testid=\"undo-move\"], [data-testid=\"try\"], [data-testid=\"delete-debt\"]') === null"))->toBeTrue()
        ->and($page->script(LOANS_FIT))->toBeTrue();
})->with('loan screens');
