<?php

declare(strict_types=1);

use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtLoanBalance;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalPayment;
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

/** Opens the form for collected loans, and waits until the choice before it is gone. */
function openCollectedForm(mixed $page): void
{
    openLoans($page, 'add-debt', '[data-testid="kind-collected"]');
    openLoans($page, 'kind-collected', '#collected-name');
    waitForLoans($page, "document.querySelectorAll('[role=\"dialog\"]').length === 1 && document.querySelector('[role=\"dialog\"]').contains(document.activeElement)");
}

/** Opens the dialog that works out a lowest amount, on top of the one that is open. */
function openInstalment(mixed $page): void
{
    $page->click('[data-testid="work-out"]');
    waitForInstalment($page);
}

/** Waits until the inner dialog is open with the cursor in its first field. */
function waitForInstalment(mixed $page): void
{
    waitForLoans($page, "document.activeElement?.id.endsWith('-original')");
}

/** Waits until the inner dialog is gone, with the first one still there and the cursor back on the button. */
function waitForForm(mixed $page): void
{
    waitForLoans($page, "document.querySelectorAll('[role=\"dialog\"]').length === 1 && document.activeElement?.dataset.testid === 'work-out'");
}

const CAN_USE = "document.querySelector('[data-testid=\"use-instalment\"]').disabled === false";

/** Whether the innermost dialog is on the screen, with nothing wider than it. */
const INSTALMENT_FITS = <<<'JS'
    (() => {
        const dialog = [...document.querySelectorAll('[role="dialog"]')].at(-1);
        const box = dialog.getBoundingClientRect();

        return box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight && dialog.scrollWidth <= dialog.clientWidth;
    })()
    JS;

it('works out the lowest amount of a new loan and what is left of it', function (int $width, string $locale, string $scheme): void {
    $sv = $locale === 'sv';
    loansSignIn($this, $this->sam, $locale);
    $visit = visit('/personal/debts');
    $page = loansPage($scheme === 'dark' ? $visit->inDarkMode() : $visit, $width);
    openCollectedForm($page);
    $page->type('#collected-name', 'Samlingslånet')
        ->type('#collected-loan-1-name', 'Lån A')
        ->type('#collected-loan-1-percent', '12')
        ->type('#collected-plan-amount', '1000');
    openInstalment($page);

    expect($page->value('#collected-loan-1-instalment-interest'))->toBe('12')
        ->and(loansText($page, '[role="dialog"]:has([data-testid="instalment"]) h2'))->toBe($sv ? 'Räkna fram minsta beloppet' : 'Work out the lowest amount')
        ->and($page->script(CAN_USE))->toBeFalse();

    $page->type('#collected-loan-1-instalment-original', '10 000')
        ->type('#collected-loan-1-instalment-months', '24');
    waitForLoansText($page, '[data-testid="monthly"]', $sv ? '470,73 kr per månad' : 'SEK 470.73 per month');
    // What is left is not told until it is said how many payments are made.
    expect($page->script("document.querySelector('[data-testid=\"left-to-pay\"]') === null"))->toBeTrue();

    // Nor when it is just typed: what is on the page was worked out without it.
    $told = $page->script(<<<'JS'
        (async () => {
            const input = document.querySelector('#collected-loan-1-instalment-paid');
            input.value = '6';
            input.dispatchEvent(new Event('input', { bubbles: true }));
            await new Promise((resolve) => requestAnimationFrame(resolve));

            return document.querySelector('[data-testid="monthly"]').innerText !== '–' && document.querySelector('[data-testid="left-to-pay"]') !== null;
        })()
        JS);
    expect($told)->toBeFalse();
    waitForLoansText($page, '[data-testid="left-to-pay"]', $sv ? '7 719,27 kr' : 'SEK 7,719.27');
    waitForLoans($page, CAN_USE);
    loansShot($page, 'instalment-'.$scheme, $width, $locale);
    expect($page->script(INSTALMENT_FITS))->toBeTrue()
        ->and(loansText($page, '[data-testid="instalment"]'))->toBe($sv ? 'Minsta belopp: 470,73 kr per månad Kvar att betala: 7 719,27 kr' : 'Lowest amount: SEK 470.73 per month Left to pay: SEK 7,719.27');

    $page->click('[data-testid="use-instalment"]');
    waitForForm($page);
    loansShot($page, 'instalment-used-'.$scheme, $width, $locale);
    expect($page->value('#collected-loan-1-name'))->toBe('Lån A')
        ->and($page->value('#collected-loan-1-percent'))->toBe('12')
        ->and($page->value('#collected-loan-1-minimum'))->toBe('470.73')
        ->and($page->value('#collected-loan-1-balance'))->toBe('7719.27')
        ->and($page->script(LOANS_FIT))->toBeTrue()
        // Nothing is stored by using it.
        ->and(PersonalDebt::query()->count())->toBe(0);

    // It is a suggestion: the lender rounds up.
    $page->clear('#collected-loan-1-minimum')->type('#collected-loan-1-minimum', '471');
    saveLoans($page, 'save-collected');
    waitForLoansText($page, 'main', 'Samlingslånet');
    $loan = PersonalDebt::query()->sole()->loans()->sole();

    expect($loan->terms()->sole()->minimum_minor)->toBe(47100)
        ->and($loan->balances()->sole()->balance_minor)->toBe(771927);
})->with('loan screens')->with(['light', 'dark']);

it('leaves what is left to pay as it is when the payments made are not known, and the other loans', function (int $width): void {
    $debt = PersonalHome::collected($this->sam);
    loansSignIn($this, $this->sam, 'sv');
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);
    openLoans($page, 'add-loan', '#new-loan-1-name');
    $page->type('#new-loan-1-balance', '5000')->type('#new-loan-1-minimum', '100')->click('[data-testid="another-loan"]');
    waitForLoans($page, "document.activeElement?.id === 'new-loan-2-name'");
    $page->type('#new-loan-2-balance', '8000');
    $page->click('[data-testid="loan-row"]:nth-of-type(2) [data-testid="work-out"]');
    waitForInstalment($page);
    $page->type('#new-loan-2-instalment-original', '10000')->type('#new-loan-2-instalment-interest', '0')->type('#new-loan-2-instalment-months', '24');
    waitForLoansText($page, '[data-testid="monthly"]', '416,67 kr per månad');
    waitForLoans($page, CAN_USE);
    $page->click('[data-testid="use-instalment"]');
    waitForForm($page);

    $values = array_map(fn (string $field): string => $page->value('#new-loan-'.$field), ['1-balance', '1-percent', '1-minimum', '2-balance', '2-percent', '2-minimum']);
    expect($values)->toBe(['5000', '', '100', '8000', '0', '416.67']);
})->with([375, 1280]);

it('works out the lowest amount where the terms of a loan are changed, without what is left', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::collected($this->sam);
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);
    loanAction($page, 'Lån A', 'loan-terms');
    openInstalment($page);

    expect($page->value('#terms-instalment-interest'))->toBe('14')
        ->and($page->script("document.querySelector('#terms-instalment-paid, [data-testid=\"left-to-pay\"]') === null"))->toBeTrue();

    $page->type('#terms-instalment-original', '10 000')->type('#terms-instalment-months', '24');
    $page->clear('#terms-instalment-interest')->type('#terms-instalment-interest', $sv ? '12,0' : '12.0');
    waitForLoansText($page, '[data-testid="monthly"]', $sv ? '470,73 kr per månad' : 'SEK 470.73 per month');
    waitForLoans($page, CAN_USE);
    loansShot($page, 'instalment-terms', $width, $locale);
    expect($page->script(INSTALMENT_FITS))->toBeTrue();
    $page->click('[data-testid="use-instalment"]');
    waitForForm($page);
    loansShot($page, 'terms-used', $width, $locale);

    expect($page->value('#terms-percent'))->toBe($sv ? '12,0' : '12.0')
        ->and($page->value('#terms-minimum'))->toBe('470.73')
        ->and($debt->loans()->firstOrFail()->terms()->count())->toBe(1);

    saveLoans($page, 'save-terms');
    waitForLoansText($page, '[data-loan="Lån A"]', $sv ? '470,73 kr' : 'SEK 470.73');
    expect($debt->loans()->firstOrFail()->terms()->sole()->only(['percent', 'minimum_minor']))->toBe(['percent' => '12.0000', 'minimum_minor' => 47073]);
})->with('loan screens');

it('works out a lowest amount by keyboard, and never sends the form behind', function (int $width): void {
    loansSignIn($this, $this->sam, 'sv');
    $page = loansPage(visit('/personal/debts'), $width);
    openCollectedForm($page);
    // All that the form behind needs but the lowest amount, so that it would be stored if it was sent.
    $page->type('#collected-name', 'Samlingslånet')
        ->type('#collected-loan-1-name', 'Lån A')
        ->type('#collected-loan-1-balance', '7000')
        ->type('#collected-loan-1-percent', '12')
        ->type('#collected-plan-amount', '1000');
    $page->keys('#collected-loan-1-minimum', 'Tab');
    expect($page->script('document.activeElement.dataset.testid'))->toBe('work-out');

    $page->keys('[data-testid="work-out"]', 'Enter');
    waitForInstalment($page);
    // Nothing to use yet, so Enter does nothing.
    $page->type('#collected-loan-1-instalment-original', '10000');
    $page->keys('#collected-loan-1-instalment-original', 'Enter');

    expect($page->script("document.querySelectorAll('[role=\"dialog\"]').length"))->toBe(2);

    $page->keys('#collected-loan-1-instalment-original', 'Escape');
    waitForForm($page);
    expect($page->value('#collected-loan-1-minimum'))->toBe('')
        ->and($page->value('#collected-loan-1-balance'))->toBe('7000');

    // It starts again with nothing of the last time but the interest.
    $page->keys('[data-testid="work-out"]', 'Enter');
    waitForInstalment($page);
    expect($page->value('#collected-loan-1-instalment-original'))->toBe('');
    $page->type('#collected-loan-1-instalment-original', '10000')->type('#collected-loan-1-instalment-months', '24');
    waitForLoans($page, CAN_USE);
    $page->keys('#collected-loan-1-instalment-months', 'Enter');
    waitForForm($page);

    expect($page->value('#collected-loan-1-minimum'))->toBe('470.73')
        ->and($page->value('#collected-loan-1-balance'))->toBe('7000')
        ->and(PersonalDebt::query()->count())->toBe(0);

    // Now Escape closes the form itself.
    $page->keys('[data-testid="work-out"]', 'Escape');
    waitForLoans($page, "!document.querySelector('[role=\"dialog\"]')");
})->with([375, 1280]);

it('says what is wrong with what a lowest amount is worked out from, and goes on when it is right', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts'), $width);
    openCollectedForm($page);
    openInstalment($page);
    $field = '#collected-loan-1-instalment-';
    $invalid = fn (): array => $page->script("[...document.querySelectorAll('[role=\"dialog\"] [aria-invalid=\"true\"]')].map(({ id }) => id.replace('collected-loan-1-instalment-', ''))");

    // Nothing is wrong with a field that is still empty.
    $page->type($field.'original', '10000');
    expect($invalid())->toBe([]);

    $page->type($field.'interest', '12')->type($field.'months', '24')->type($field.'paid', '25');
    waitForLoansText($page, $field.'paid-error', $sv ? 'Ange ett heltal från 0 till 24.' : 'Enter a whole number from 0 to 24.');
    loansShot($page, 'instalment-wrong', $width, $locale);
    expect($invalid())->toBe(['paid'])
        ->and($page->script(CAN_USE))->toBeFalse()
        ->and(loansText($page, '[data-testid="monthly"]'))->toBe('–')
        ->and($page->script(INSTALMENT_FITS))->toBeTrue();

    $page->clear($field.'paid')->type($field.'paid', '24');
    waitForLoansText($page, '[data-testid="left-to-pay"]', $sv ? '0,00 kr' : 'SEK 0.00');
    waitForLoans($page, CAN_USE);
    expect($invalid())->toBe([]);

    // From the moment something else is typed, the figures on the page are not what is used.
    $isOff = $page->script(<<<'JS'
        (async () => {
            const input = document.querySelector('#collected-loan-1-instalment-months');
            input.value = '36';
            input.dispatchEvent(new Event('input', { bubbles: true }));
            await new Promise((resolve) => requestAnimationFrame(resolve));

            return document.querySelector('[data-testid="use-instalment"]').disabled;
        })()
        JS);
    expect($isOff)->toBeTrue();
    waitForLoansText($page, '[data-testid="monthly"]', $sv ? '332,14 kr' : 'SEK 332.14');

    // Only the server knows this limit.
    $page->clear($field.'interest')->type($field.'interest', '120');
    waitForLoans($page, "document.querySelector('#collected-loan-1-instalment-interest').getAttribute('aria-invalid') === 'true'");
    expect($invalid())->toBe(['interest'])
        ->and($page->script(CAN_USE))->toBeFalse();

    $page->clear($field.'interest')->type($field.'interest', $sv ? '6,2575' : '6.2575');
    waitForLoansText($page, '[data-testid="monthly"]', $sv ? '305,39 kr' : 'SEK 305.39');
    expect($invalid())->toBe([]);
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
    chooseLoans($page, '#collected-plan-way', $sv ? 'Lägsta belopp' : 'The lowest amount');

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
        ->and(loansText($page, '[data-testid="paying"]'))->toBe($sv ? '1 800,00 kr/mån (fast belopp)' : 'SEK 1,800.00 a month (fixed amount)')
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
    $sv = $locale === 'sv';
    $debt = PersonalHome::collected($this->sam, from: '2026-12');
    $months = resolve(PersonalMonthEditor::class);
    $this->travelTo('2026-12-20 10:00:00');
    $months->close($months->open($this->sam, PersonalHome::month('2026-12')), true);
    $this->travelTo('2027-01-10 10:00:00');
    [$first, $second] = $debt->loans()->orderBy('position')->pluck('id')->all();
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);
    openLoans($page, 'new-balance', "#loan-balance-{$first}");
    $page->type("#loan-balance-{$first}", '38 000')
        ->type("#loan-balance-{$second}", '14 000')
        ->fill('#loan-balances-month', '2026-12');

    $refusal = $sv ? 'Skulden har en rad den månaden som är stängd eller redan betald.' : 'The debt has a line that month which is closed or already paid.';

    expect(loansText($page, '[role="dialog"]'))->not->toContain($refusal);

    $page->click('[data-testid="save-balances"]');
    waitForLoansText($page, '[role="dialog"]', $refusal);

    expect($page->value("#loan-balance-{$first}"))->toBe('38 000')
        ->and($page->value("#loan-balance-{$second}"))->toBe('14 000')
        ->and($page->script(LOANS_FIT))->toBeTrue()
        ->and(DebtLoanBalance::query()->orderBy('balance_minor')->pluck('balance_minor')->all())->toBe([1500000, 4000000]);
})->with('loan screens');

it('gives a loan that starts later no balance before it does, and keeps what was typed', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::collected($this->sam);
    [$later] = resolve(LoanEditor::class)->add($debt, PersonalHome::month('2027-04'), [PersonalHome::loan('Lån C', 1000000)]);
    $first = $debt->loans()->where('name', 'Lån A')->sole()->id;
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);
    openLoans($page, 'new-balance', "#loan-balance-{$first}");
    $isOff = "document.querySelector('#loan-balance-{$later->id}').disabled";
    loansShot($page, 'balances-later', $width, $locale);

    expect(loansText($page, '[data-balance="Lån C"]'))->toContain($sv ? 'börjar april 2027' : 'starts in April 2027')
        ->and($page->script($isOff))->toBeTrue()
        ->and($page->script(LOANS_FIT))->toBeTrue();

    $page->type("#loan-balance-{$first}", '38 000')->fill('#loan-balances-month', '2027-05');
    waitForLoans($page, "!{$isOff}");
    $page->type("#loan-balance-{$later->id}", '9 000')->fill('#loan-balances-month', '2027-01');

    expect($page->value("#loan-balance-{$first}"))->toBe('38 000')
        ->and($page->value("#loan-balance-{$later->id}"))->toBe('9 000');

    // What is typed there is not dropped without a word.
    $page->click('[data-testid="save-balances"]');
    $refusal = $sv ? 'Välj april 2027 eller senare' : 'Choose April 2027 or later';
    waitForLoansText($page, '[data-balance="Lån C"]', $refusal);

    // It is gone with a month that fits, and back with one that does not.
    $page->fill('#loan-balances-month', '2027-05');
    waitForLoans($page, "!document.querySelector('[data-balance=\"Lån C\"]').innerText.includes('{$refusal}')");
    $page->fill('#loan-balances-month', '2027-01');
    waitForLoansText($page, '[data-balance="Lån C"]', $refusal);

    // And it can be cleared where it is.
    expect($page->script($isOff))->toBeFalse();

    $page->clear("#loan-balance-{$later->id}");
    waitForLoans($page, $isOff);

    expect(loansText($page, '[data-balance="Lån C"]'))->not->toContain($refusal);

    saveLoans($page, 'save-balances');
    waitForLoansText($page, '[data-loan="Lån A"]', $sv ? '38 000,00' : '38,000.00');
})->with('loan screens');

it('suggests a month in which the terms of a loan can change', function (int $width, string $locale): void {
    $debt = PersonalHome::collected($this->sam);
    resolve(LoanEditor::class)->add($debt, PersonalHome::month('2027-04'), [PersonalHome::loan('Lån C', 1000000)]);
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);
    loanAction($page, 'Lån C', 'loan-terms');

    expect($page->value('#terms-from'))->toBe('2027-04');

    chooseLoans($page, '#terms-loan', 'Lån A');

    expect($page->value('#terms-from'))->toBe('2027-01');

    chooseLoans($page, '#terms-loan', 'Lån C');

    expect($page->value('#terms-from'))->toBe('2027-04');

    $page->clear('#terms-percent')->type('#terms-percent', '12');
    saveLoans($page, 'save-terms');
    waitForLoansText($page, '[data-loan="Lån C"]', '12 %');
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

    chooseLoans($page, '#try-way', $sv ? 'Lägsta belopp' : 'The lowest amount');
    waitForLoans($page, "!document.querySelector('#try-amount') && document.querySelector('[data-testid=\"tried\"]')?.getAttribute('aria-busy') === 'false'");
    waitForLoansText($page, '[data-testid="tried"]', $sv ? '19 390,10 kr' : 'SEK 19,390.10');
    $page->click('[data-testid="use"]');
    waitForLoansText($page, '[data-testid="paying"]', $sv ? '1 300,00 kr/mån (lägsta belopp)' : 'SEK 1,300.00 a month (lowest amount)');

    expect($debt->plans()->orderByDesc('id')->firstOrFail()->way)->toBe(PaymentWay::Minimum);

    // An amount that the way in use has no field for is not tried.
    waitForLoans($page, "!document.querySelector('[data-testid=\"tried\"]')");
    chooseLoans($page, '#try-way', $sv ? 'Fast belopp' : 'Fixed amount');
    $page->type('#try-amount', '2500');
    waitForLoans($page, "document.querySelector('[data-testid=\"tried\"]')?.getAttribute('aria-busy') === 'false'");
    chooseLoans($page, '#try-way', $sv ? 'Lägsta belopp' : 'The lowest amount');
    $page->wait(1);

    expect($page->script("document.querySelector('[data-testid=\"tried\"]') === null"))->toBeTrue();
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
        ->and(loansText($moved, '[role="dialog"]'))->toContain($sv ? 'med allt som är angivet om det: Lån A.' : 'with all that is entered about it: Lån A.')
        // Another loan is left, and so is the debt.
        ->and(loansText($moved, '[role="dialog"]'))->not->toContain($sv ? 'kommer inte tillbaka' : 'does not come back');
    loansShot($moved, 'undo', $width, $locale);

    $moved->click('[data-testid="confirm-delete"]');
    waitForLoans($moved, "!document.querySelector('[data-loan=\"Lån A\"]') && document.activeElement?.id === 'debt-loans'");

    expect($loan->refresh()->isMoved())->toBeFalse()
        ->and($moved->script(LOANS_FIT))->toBeTrue();
})->with('loan screens');

it('says that a replaced payment does not come back when the debt goes with the move', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $loan = PersonalHome::debt($this->sam);
    $collected = PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], from: '2027-01', moves: [$loan]);
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$collected->id), $width);
    waitForLoans($page, "document.querySelector('[data-testid=\"undo-move\"]')");
    $page->click('[data-testid="undo-move"]');
    waitForLoans($page, "document.querySelector('[role=\"dialog\"]')");

    expect(loansText($page, '[role="dialog"]'))->toContain($sv
        ? 'så Samlingslånet tas också bort. En betalning som den ersatte kommer inte tillbaka.'
        : 'so Samlingslånet is deleted too. A payment it took the place of does not come back.')
        ->and($page->script(LOANS_FIT))->toBeTrue();
})->with('loan screens');

it('keeps a debt that was picked to move while the month changes, and says when it cannot', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $loan = PersonalHome::debt($this->sam);
    $debt = PersonalHome::collected($this->sam);
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts/'.$debt->id), $width);
    openLoans($page, 'add-loan', '#new-loan-1-name');
    $page->type('#new-loan-1-name', 'Lån C')
        ->type('#new-loan-1-balance', '19 000')
        ->type('#new-loan-1-percent', '12')
        ->type('#new-loan-1-minimum', '500')
        ->click('[data-move="Privatlån"]');
    $isPicked = "document.querySelector('[data-move=\"Privatlån\"]').getAttribute('aria-checked') === 'true'";
    waitForLoans($page, $isPicked);
    $page->fill('#new-loan-month', '0007-01')->fill('#new-loan-month', '')->fill('#new-loan-month', '2026-12');
    waitForLoansText($page, '[data-testid="moves"]', $sv ? 'Kan flyttas från januari 2027' : 'Can move from January 2027');

    expect($page->script($isPicked))->toBeTrue();

    $page->click('[data-testid="save-loans"]')->wait(1);
    loansShot($page, 'move-refused', $width, $locale);

    expect($page->script("document.querySelector('[role=\"dialog\"]') !== null"))->toBeTrue()
        ->and($page->script("document.querySelector('[data-move=\"Privatlån\"]').getAttribute('aria-invalid')"))->toBe('true')
        ->and($page->script(LOANS_FIT))->toBeTrue()
        ->and($debt->loans()->count())->toBe(2);

    $page->fill('#new-loan-month', '2027-01');
    waitForLoans($page, "document.querySelector('[data-move=\"Privatlån\"]').getAttribute('aria-invalid') !== 'true'");

    expect($page->script($isPicked))->toBeTrue();

    saveLoans($page, 'save-loans');

    expect($debt->loans()->count())->toBe(3)
        ->and($loan->refresh()->isMoved())->toBeTrue();
})->with('loan screens');

it('keeps a debt that was picked to move while the currency changes', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $loan = PersonalHome::debt($this->sam);
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts'), $width);
    openLoans($page, 'add-debt', '[data-testid="kind-collected"]');
    openLoans($page, 'kind-collected', '#collected-name');
    $page->type('#collected-name', 'Samlingslånet')
        ->type('#collected-loan-1-name', 'Lån A')
        ->type('#collected-loan-1-balance', '19 000')
        ->type('#collected-loan-1-percent', '12')
        ->type('#collected-plan-amount', '1800')
        ->click('[data-move="Privatlån"]')
        ->clear('#collected-currency')
        ->type('#collected-currency', 'EUR');
    waitForLoansText($page, '[data-testid="moves"]', $sv ? 'Skulden är i SEK' : 'The debt is in SEK');
    $page->click('[data-testid="save-collected"]')->wait(1);

    expect(PersonalDebt::query()->count())->toBe(1);

    $page->clear('#collected-currency')->type('#collected-currency', 'SEK');
    waitForLoans($page, "document.querySelector('[data-move=\"Privatlån\"]').getAttribute('aria-checked') === 'true' && document.querySelector('[data-move=\"Privatlån\"]').getAttribute('aria-invalid') !== 'true'");
    saveLoans($page, 'save-collected');

    expect($loan->refresh()->isMoved())->toBeTrue();
})->with('loan screens');

it('keeps a payment that was picked to be replaced while the currency changes', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    PersonalHome::payment($this->sam, 'Samlad faktura', 180000);
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts'), $width);
    openLoans($page, 'add-debt', '[data-testid="kind-collected"]');
    openLoans($page, 'kind-collected', '#collected-name');
    $page->type('#collected-name', 'Samlingslånet')
        ->type('#collected-loan-1-name', 'Lån A')
        ->type('#collected-loan-1-balance', '40 000')
        ->type('#collected-loan-1-percent', '14')
        ->type('#collected-plan-amount', '1800');
    chooseLoans($page, '#collected-replaces', 'Samlad faktura');
    $page->clear('#collected-currency')->type('#collected-currency', 'EUR');
    waitForLoansText($page, '[role="dialog"]', $sv ? 'Betalningen är i SEK och skulden i EUR.' : 'The payment is in SEK and the debt in EUR.');
    loansShot($page, 'replace-refused', $width, $locale);

    expect(loansText($page, '#collected-replaces'))->toBe('Samlad faktura')
        ->and($page->script("document.querySelector('#collected-replaces').getAttribute('aria-invalid')"))->toBe('true')
        ->and($page->script(LOANS_FIT))->toBeTrue();

    $page->click('[data-testid="save-collected"]')->wait(1);

    expect(PersonalDebt::query()->count())->toBe(0);

    $page->clear('#collected-currency')->type('#collected-currency', 'SEK');
    waitForLoans($page, "document.querySelector('#collected-replaces').getAttribute('aria-invalid') !== 'true'");
    saveLoans($page, 'save-collected');

    // The debt took its place.
    expect(PersonalDebt::query()->sole()->currency)->toBe('SEK')
        ->and(PersonalPayment::query()->sole()->last_month?->format('Y-m'))->toBe('2026-12');
})->with('loan screens');

it('says nothing of the picked payment while the currency is half typed', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    PersonalHome::payment($this->sam, 'Samlad faktura', 18000, currency: 'EUR');
    loansSignIn($this, $this->sam, $locale);
    $page = loansPage(visit('/personal/debts'), $width);
    openLoans($page, 'add-debt', '[data-testid="kind-collected"]');
    openLoans($page, 'kind-collected', '#collected-name');
    $page->type('#collected-name', 'Samlingslånet')
        ->type('#collected-loan-1-name', 'Lån A')
        ->type('#collected-loan-1-balance', '4000')
        ->type('#collected-loan-1-percent', '14')
        ->type('#collected-plan-amount', '180')
        ->clear('#collected-currency')
        ->type('#collected-currency', 'EUR');
    chooseLoans($page, '#collected-replaces', 'Samlad faktura');
    $page->clear('#collected-currency')->type('#collected-currency', 'EU')->wait(0.5);

    // The household's own currency is not what is meant.
    expect(loansText($page, '[role="dialog"]'))->not->toContain($sv ? 'Betalningen är i EUR' : 'The payment is in EUR')
        ->and($page->script("document.querySelector('#collected-replaces').getAttribute('aria-invalid')"))->not->toBe('true');

    $page->click('[data-testid="save-collected"]');
    waitForLoansText($page, '[role="dialog"]', $sv ? 'Ange en valutakod som SEK.' : 'Enter a currency code like SEK.');

    expect(PersonalDebt::query()->count())->toBe(0);

    $page->clear('#collected-currency')->type('#collected-currency', 'EUR');
    saveLoans($page, 'save-collected');

    expect(PersonalDebt::query()->sole()->currency)->toBe('EUR')
        ->and(PersonalPayment::query()->sole()->last_month?->format('Y-m'))->toBe('2026-12');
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
