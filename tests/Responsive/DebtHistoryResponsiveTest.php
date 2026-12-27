<?php

declare(strict_types=1);

use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\OlderBalances;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\PersonalHome;

/*
 * The history of the debts on a phone and on a wide screen, in both languages, and what is entered for it. It is December 2026.
 *
 * Billånet is 60 000 at 6 % from August, to be paid with 1 500 a month, and Kreditkort a bill of 10 000 from October. Soffan is a
 * new debt from November: 6 000 without interest, 500 a month.
 */

const HISTORY_FITS = 'document.documentElement.scrollWidth <= window.innerWidth';

const HISTORY_DIALOG_FITS = <<<'JS'
    (() => {
        const dialog = document.querySelector('[role="dialog"]');
        const box = dialog.getBoundingClientRect();

        return box.left >= 0 && box.right <= window.innerWidth && dialog.scrollWidth <= dialog.clientWidth;
    })()
    JS;

dataset('history screens', [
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

function debtHistorySignIn(mixed $test, User $user, string $locale = 'sv'): void
{
    User::query()->update(['locale' => $locale]);
    $test->actingAs($user->refresh())->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()]);
}

function waitForHistory(mixed $page, string $condition): void
{
    $page->script(waitUntilScript($condition));
}

/** The page at a width, once its history is there. */
function historyPage(mixed $visit, int $width = 375, string $shows = '[data-testid="history-headline"]'): mixed
{
    $page = $visit->resize($width, 812)->assertNoSmoke();
    $page->script(pageRenderedScript());
    waitForHistory($page, 'document.querySelector('.json_encode($shows, JSON_THROW_ON_ERROR).')');

    return $page;
}

/** The text of an element with ordinary spaces. */
function historyText(mixed $page, string $selector = '[data-testid="debt-history"]'): string
{
    return (string) $page->script('(document.querySelector('.json_encode($selector, JSON_THROW_ON_ERROR).')?.innerText ?? "").replace(/\s+/g, " ").trim()');
}

function waitForHistoryText(mixed $page, string $selector, string $text): void
{
    waitForHistory($page, '(document.querySelector('.json_encode($selector, JSON_THROW_ON_ERROR).')?.innerText ?? "").replace(/\s+/g, " ").includes('.json_encode($text, JSON_THROW_ON_ERROR).')');
}

function historyShot(mixed $page, string $name, int $width, string $locale = 'sv'): void
{
    // Without the fade of a dialog, and once the charts have stopped moving.
    $page->script(waitUntilScript('document.getAnimations().every((animation) => animation.playState !== "running")'));
    $page->script(waitUntilScript(<<<'JS'
        (() => {
            const drawn = [...document.querySelectorAll('[data-testid="debt-history"] svg path')].map((path) => path.getAttribute('d')).join();

            if (window.historyCharts?.drawn !== drawn) {
                window.historyCharts = { drawn, since: performance.now() };
            }

            return drawn === '' || performance.now() - window.historyCharts.since > 900;
        })()
        JS));
    $page->screenshot(! $page->script("document.querySelector('[role=\"dialog\"]') !== null"), "history-{$name}-{$width}-{$locale}");
}

function saveHistory(mixed $page, string $button): void
{
    $page->click("[data-testid=\"{$button}\"]");
    waitForHistory($page, "!document.querySelector('[role=\"dialog\"]')");
}

/** Chooses all of the history, and not the last 12 months. */
function wholeHistory(mixed $page): void
{
    $page->script("document.querySelector('[data-testid=\"history-period\"] input[value=\"all\"]').click()");
    waitForHistory($page, "document.querySelector('[data-testid=\"history-period\"] input[value=\"all\"]').checked");
}

/** What was really paid in a month, in the owner's own month. */
function paidThen(User $owner, PersonalDebt $debt, string $month, int $minor): void
{
    $months = resolve(PersonalMonthEditor::class);
    $now = now();
    test()->travelTo($month.'-17 10:00:00');
    $opened = PersonalMonth::query()->where('user_id', $owner->id)->where('month', $month.'-01')->first() ?? $months->open($owner, PersonalHome::month($month));
    test()->travelTo($now);
    $months->payDebt($opened, $debt, ['amount' => Money::of($minor, $debt->currency)]);
}

/** @return array{car: PersonalDebt, card: PersonalDebt, sofa: PersonalDebt} */
function historyDebts(User $sam): array
{
    $debts = resolve(DebtEditor::class);
    $car = PersonalHome::debt($sam, 'Billånet', balance: 6000000, from: '2026-08', plan: PersonalHome::plan('2026-08', 150000), percent: '6');
    $card = PersonalHome::debt($sam, 'Kreditkort', DebtKind::Card, 1000000, '2026-10', PersonalHome::plan('2026-10', 100000, purchases: 60000), '18');
    $sofa = PersonalHome::debt($sam, 'Soffan', DebtKind::Instalment, 600000, '2026-11', PersonalHome::plan('2026-11', 50000), '0');
    $debts->change($sofa, ['is_new' => true]);

    foreach (['2026-08' => 100000, '2026-09' => 150000, '2026-10' => 150000, '2026-11' => 200000] as $month => $minor) {
        paidThen($sam, $car, $month, $minor);
    }

    $debts->setBalance($card, PersonalHome::month('2026-11'), Money::of(1180000, 'SEK'));

    return ['car' => $car, 'card' => $card, 'sofa' => $sofa];
}

it('tells how all debts have changed', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    historyDebts($this->sam);
    debtHistorySignIn($this, $this->sam, $locale);
    $page = historyPage(visit('/personal/debts'), $width);
    historyShot($page, 'all', $width, $locale);

    $headline = historyText($page, '[data-testid="history-headline"]');
    expect($headline)->toStartWith($sv ? 'Du är skyldig ' : 'You owe ')
        ->toContain($sv ? 'efter betalningen i december, enligt plan' : 'after the payment in December, by plan')
        ->toContain($sv ? 'än i juli' : 'than in July')
        ->and(historyText($page, '[data-testid="history-started"]'))->toContain($sv ? 'Det som började följas efter juli' : 'What began to be followed after July')
        ->and(historyText($page, '[data-testid="line-chart-marks"]'))->toContain($sv ? 'Kreditkort började följas' : 'Kreditkort began to be followed')
        ->and(historyText($page, '[data-testid="line-chart-legend"]'))->toContain($sv ? 'Utan Kreditkort' : 'Without Kreditkort', $sv ? 'Prognos' : 'Forecast')
        ->and(historyText($page, '[data-testid="history-sums"]'))->toContain(
            $sv ? 'Ränta och avgifter hittills i år' : 'Interest and fees so far this year',
            $sv ? 'Betalt utöver planen sedan start 500,00 kr' : 'Paid beyond the plan since the start SEK 500.00',
            $sv ? 'Mindre än planen 1 månad (augusti)' : 'Less than planned 1 month (August)',
        )
        ->and($page->script(HISTORY_FITS))->toBeTrue();

    // The latest first, and the present one is not over.
    expect($page->script("[...document.querySelectorAll('[data-history-month]')].map((row) => row.dataset.historyMonth)"))->toBe(['2026-12', '2026-11', '2026-10', '2026-09', '2026-08'])
        ->and(historyText($page, '[data-history-month="2026-12"]'))->toContain($sv ? 'hittills' : 'so far', $sv ? 'enligt plan' : 'by plan', $sv ? 'beräknat' : 'expected')
        ->and(historyText($page, '[data-history-month="2026-11"] [data-column="new"]'))->toBe($sv ? '6 600,00 kr delvis beräknat' : 'SEK 6,600.00 partly expected')
        ->and(historyText($page, '[data-testid="history-notes"]'))->toBe($sv ? 'Mindre än planen: Billånet' : 'Less than planned: Billånet');

    // It is the last on the page.
    expect($page->script("document.querySelector('[data-testid=\"debt-history\"]').compareDocumentPosition(document.querySelector('[data-debt]')) === Node.DOCUMENT_POSITION_PRECEDING"))->toBeTrue();
})->with('history screens');

it('names every debt the line lacks, for each stretch by itself', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    PersonalHome::debt($this->sam, 'Billånet', from: '2026-07', plan: PersonalHome::plan('2026-07'));
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 500000, '2026-09', PersonalHome::plan('2026-09', 50000), '18');
    PersonalHome::debt($this->sam, 'Soffan', DebtKind::Instalment, 600000, '2026-11', PersonalHome::plan('2026-11', 50000), '0');
    debtHistorySignIn($this, $this->sam, $locale);
    $page = historyPage(visit('/personal/debts'), $width);
    historyShot($page, 'two-missing', $width, $locale);

    expect($page->script("[...document.querySelectorAll('[data-testid=\"line-chart-legend\"] li')].map((item) => item.innerText.trim())"))->toBe($sv
        ? ['Skyldig efter', 'Utan Kreditkort och Soffan', 'Utan Soffan', 'Prognos']
        : ['Owed after', 'Without Kreditkort and Soffan', 'Without Soffan', 'Forecast'])
        ->and($page->script("document.querySelectorAll('[data-testid=\"line-chart-marks\"] li').length"))->toBe(2)
        ->and($page->script(HISTORY_FITS))->toBeTrue();
})->with('history screens');

it('says when a debt with older balances begins, and lets them be seen', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $car = PersonalHome::debt($this->sam, 'Billånet', from: '2027-03', plan: PersonalHome::plan('2027-03'));
    PersonalHome::debt($this->sam, 'Soffan', from: '2027-05', plan: PersonalHome::plan('2027-05'));
    resolve(OlderBalances::class)->put($car, ['2026-10' => Money::of(2200000, 'SEK'), '2025-06' => Money::of(2600000, 'SEK')]);
    debtHistorySignIn($this, $this->sam, $locale);

    foreach (['/personal/debts', '/personal/debts/'.$car->id] as $path) {
        $page = historyPage(visit($path), $width, '[data-testid="history-begins"]');
        expect(historyText($page, '[data-testid="history-begins"]'))->toBe($sv ? 'Det finns ingen historik än. Den börjar i mars 2027.' : 'There is no history yet. It begins in March 2027.')
            ->and($page->script("document.querySelectorAll('[data-testid=\"history-period\"] input').length"))->toBe(2);
    }

    expect($page->script("document.querySelectorAll('[data-history-older]').length"))->toBe(1);
    wholeHistory($page);
    waitForHistory($page, "document.querySelectorAll('[data-history-older]').length === 2");
    historyShot($page, 'begins-older', $width, $locale);
})->with('history screens');

it('opens a month with the keyboard, and has names for a screen reader', function (int $width): void {
    historyDebts($this->sam);
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts'), $width);

    $page->script("document.querySelector('[data-history-month=\"2026-11\"] button').focus()");
    $page->keys('[data-history-month="2026-11"] button', 'Enter');
    waitForHistory($page, "document.querySelector('[data-history-debt=\"Soffan\"]')");
    historyShot($page, 'month-open', $width);

    expect($page->script("document.querySelector('[data-history-month=\"2026-11\"] button').getAttribute('aria-expanded')"))->toBe('true')
        ->and($page->script("document.querySelectorAll('[data-history-debt]').length"))->toBe(3)
        ->and($page->script("document.querySelector('[data-testid=\"debt-history\"]').getAttribute('aria-labelledby')"))->toBe('debt-history')
        ->and(historyText($page, '#debt-history'))->toBe('Historik')
        // The headings are in order, the charts say what they show, and the table and the choice have names.
        ->and($page->script("[...document.querySelectorAll('[data-testid=\"debt-history\"] h2, [data-testid=\"debt-history\"] h3')].map((heading) => heading.tagName)"))->toBe(['H2', 'H3', 'H3'])
        ->and($page->script("[...document.querySelectorAll('[data-testid=\"debt-history\"] [role=\"img\"]')].map((chart) => chart.getAttribute('aria-label'))"))->toBe([
            'Vad som är kvar att betala efter varje månad, från augusti 2026 till december 2027.',
            'Vad som betalades varje månad under linjen, och ny skuld och ränta över den.',
        ])
        ->and($page->script("document.querySelector('[data-testid=\"history-table\"]').getAttribute('aria-label')"))->toBe('Historik månad för månad')
        ->and($page->script("[...document.querySelectorAll('[data-testid=\"history-period\"] input[type=\"radio\"]')].map((radio) => radio.labels[0].innerText)"))->toBe(['12 månader', 'Allt'])
        ->and(historyText($page, '[data-testid="history-period"] legend'))->toBe('Period')
        ->and($page->script("[...document.querySelectorAll('[data-testid=\"history-table\"] thead th')].every((cell) => cell.scope === 'col')"))->toBeTrue()
        ->and($page->script(HISTORY_FITS))->toBeTrue();

    if ($width === 375) {
        expect($page->script(firstColumnStaysScript()))->toBe([]);
    }
})->with([375, 1280]);

it('has every figure of a chart in the table under it', function (): void {
    historyDebts($this->sam);
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts'), 1280);
    $page->script("document.querySelectorAll('[data-testid=\"debt-history\"] details').forEach((details) => details.open = true)");
    historyShot($page, 'numbers', 1280);

    // Five months, and a forecast for a year.
    expect($page->script("document.querySelectorAll('[data-testid=\"line-chart-data\"] tbody tr').length"))->toBe(17)
        ->and($page->script("document.querySelectorAll('[data-testid=\"stacked-bar-data\"] tbody tr').length"))->toBe(5)
        ->and(historyText($page, '[data-testid="stacked-bar-data"] tbody tr:last-child'))->toContain('enligt plan', 'beräknat')
        ->and(historyText($page, '[data-testid="line-chart-data"]'))->toContain('utan Kreditkort');
});

it('remembers the period, and has a long history in it', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $car = PersonalHome::debt($this->sam, 'Billånet', balance: 12000000, from: '2023-03', plan: PersonalHome::plan('2023-03', 200000), percent: '6');
    debtHistorySignIn($this, $this->sam, $locale);
    $page = historyPage(visit('/personal/debts/'.$car->id), $width);
    historyShot($page, 'long-12', $width, $locale);

    expect($page->script("document.querySelectorAll('[data-history-month]').length"))->toBe(12)
        ->and(historyText($page, '[data-testid="history-headline"]'))->toContain($sv ? 'mindre än i december 2025' : 'less than in December 2025');

    wholeHistory($page);
    waitForHistory($page, "document.querySelectorAll('[data-history-month]').length === 46");
    historyShot($page, 'long-all', $width, $locale);
    expect(historyText($page, '[data-testid="history-headline"]'))->toContain($sv ? 'mindre än i februari 2023' : 'less than in February 2023')
        ->and($page->script(HISTORY_FITS))->toBeTrue();

    $page->navigate('/personal/debts');
    waitForHistory($page, "document.querySelector('[data-testid=\"history-headline\"]')");
    expect($page->script("document.querySelector('[data-testid=\"history-period\"] input[value=\"all\"]').checked"))->toBeTrue();
})->with('history screens');

it('adds older balances, several at once, and removes one', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    ['car' => $car] = historyDebts($this->sam);
    debtHistorySignIn($this, $this->sam, $locale);
    $page = historyPage(visit('/personal/debts/'.$car->id), $width);

    $page->click('[data-testid="add-older"]');
    waitForHistory($page, "document.activeElement?.id === 'older-1-amount'");
    // The month before the first one is suggested, and then the one before that.
    expect($page->script("document.querySelector('#older-1-month').value"))->toBe('2026-07');
    $page->click('#older-add');
    waitForHistory($page, "document.activeElement?.id === 'older-2-amount'");
    expect($page->script("document.querySelector('#older-2-month').value"))->toBe('2026-06');

    $page->fill('#older-1-month', '2026-08');
    $page->type('#older-1-amount', '61000');
    $page->fill('#older-2-month', '2025-10');
    $page->type('#older-2-amount', '75000');
    $page->click('[data-testid="save-older"]');
    // The server refuses a month that is the debt's own, at its row, and what is typed stays.
    waitForHistory($page, "document.querySelector('div:has(> #older-1-month) [data-slot=\"input-error\"]').innerText.trim() !== ''");
    historyShot($page, 'older-refused', $width, $locale);
    expect($page->script("document.querySelector('#older-2-amount').value"))->toBe('75000')
        ->and($page->script("document.querySelectorAll('[role=\"dialog\"] [data-testid=\"api-action-alert\"]').length"))->toBe(0)
        ->and($page->script(HISTORY_DIALOG_FITS))->toBeTrue()
        // The month and its year are not cut.
        ->and($page->script("document.querySelector('#older-1-month').clientWidth"))->toBeGreaterThan(180)
        ->and($car->olderBalances()->count())->toBe(0);

    // One more row changes nothing about the others, but without it they may have moved.
    $page->click('#older-add');
    waitForHistory($page, "document.activeElement?.id === 'older-3-amount'");
    expect($page->script("document.querySelector('div:has(> #older-1-month) [data-slot=\"input-error\"]').innerText.trim()"))->not->toBe('');
    $page->click('[data-testid="older-row"]:nth-child(3) button');
    waitForHistory($page, "document.querySelectorAll('[data-testid=\"older-row\"]').length === 2");
    waitForHistory($page, "(document.querySelector('div:has(> #older-1-month) [data-slot=\"input-error\"]')?.innerText ?? '').trim() === ''");

    $page->fill('#older-1-month', '2026-02');
    saveHistory($page, 'save-older');
    // They are from long ago, so all of the history is shown.
    waitForHistory($page, "document.querySelectorAll('[data-history-older]').length === 2");
    historyShot($page, 'older', $width, $locale);

    expect(historyText($page, '[data-history-older="2025-10"]'))->toContain($sv ? '75 000,00 kr' : 'SEK 75,000.00', '–')
        ->and(historyText($page, '[data-history-older="2026-02"]'))->toContain($sv ? '−14 000,00 kr' : '-SEK 14,000.00')
        ->and(historyText($page, '[data-testid="history-table"]'))->toContain($sv ? 'Bara saldot är känt: det före månadens betalning' : "Only the balance is known: the one before that month's payment")
        ->and(historyText($page, '[data-testid="line-chart-legend"]'))->toContain($sv ? 'Mellan två saldon' : 'Between two balances')
        ->and($page->script(HISTORY_FITS))->toBeTrue();

    $page->click($sv ? '[aria-label="Ta bort det äldre saldot för februari 2026"]' : '[aria-label="Remove the older balance of February 2026"]');
    waitForHistory($page, "document.querySelector('[data-testid=\"confirm-delete\"]')");
    $page->click('[data-testid="confirm-delete"]');
    waitForHistory($page, "document.querySelectorAll('[data-history-older]').length === 1");
    waitForHistory($page, "document.activeElement?.id === 'debt-history'");

    expect($car->olderBalances()->sole()->month->format('Y-m'))->toBe('2025-10');
})->with('history screens');

it('says why there are no older balances to enter', function (): void {
    ['sofa' => $sofa] = historyDebts($this->sam);
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts/'.$sofa->id));
    historyShot($page, 'no-older', 375);

    expect(historyText($page, '[data-testid="no-older"]'))->toContain('markerad som ny')
        ->and($page->script("document.querySelectorAll('[data-testid=\"add-older\"]').length"))->toBe(0);
});

it('asks whether a debt is new, and refuses it when there are older balances', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $car = PersonalHome::debt($this->sam, 'Billånet', from: '2026-10', plan: PersonalHome::plan('2026-10'));
    debtHistorySignIn($this, $this->sam, $locale);
    $page = historyPage(visit('/personal/debts'), $width);

    $page->click('[data-testid="add-debt"]');
    $page->click('[data-testid="kind-instalment"]');
    waitForHistory($page, "document.querySelector('#debt-is-new')");
    expect($page->script("document.querySelector('#debt-is-new').getAttribute('aria-checked')"))->toBe('false')
        ->and($page->script("document.querySelector('label[for=\"debt-is-new\"]').innerText"))->toBe($sv ? 'Är det en ny skuld?' : 'Is it a new debt?');
    $page->type('#debt-name', 'Soffan');
    $page->type('#debt-amount', '6000');
    $page->type('#debt-plan-amount', '500');
    $page->click('#debt-is-new');
    historyShot($page, 'is-new', $width, $locale);
    expect($page->script(HISTORY_DIALOG_FITS))->toBeTrue();
    saveHistory($page, 'save-debt');
    waitForHistoryText($page, '[data-history-month="2026-12"] [data-column="new"]', $sv ? '6 000,00' : '6,000.00');
    expect(PersonalDebt::query()->where('name', 'Soffan')->sole()->is_new)->toBeTrue();

    resolve(OlderBalances::class)->put($car, ['2026-08' => Money::of(2100000, 'SEK')]);
    $page = historyPage(visit('/personal/debts/'.$car->id), $width);
    $page->click('[data-testid="edit-debt"]');
    waitForHistory($page, "document.querySelector('#debt-is-new')");
    $page->click('#debt-is-new');
    $page->click('[data-testid="save-debt"]');
    waitForHistory($page, "document.querySelector('#debt-is-new-error').innerText.trim() !== ''");
    historyShot($page, 'is-new-refused', $width, $locale);
    expect($car->refresh()->is_new)->toBeFalse();
})->with('history screens');

it('asks what is newly borrowed when a balance is above the forecast', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $car = PersonalHome::debt($this->sam, 'Billånet', from: '2026-11', plan: PersonalHome::plan('2026-11'));
    debtHistorySignIn($this, $this->sam, $locale);
    $page = historyPage(visit('/personal/debts/'.$car->id), $width);

    // 20 000 and 200 in interest less 1 000 is 19 200 in December.
    $page->click('[data-testid="new-balance"]');
    waitForHistory($page, "document.querySelector('#balance-amount')");
    $page->type('#balance-amount', '19000');
    expect($page->script("document.querySelectorAll('#balance-borrowed').length"))->toBe(0);
    $page->clear('#balance-amount')->type('#balance-amount', '24200');
    waitForHistory($page, "document.querySelector('#balance-borrowed')");
    expect($page->script("document.querySelector('#balance-borrowed').value"))->toBe('')
        ->and(historyText($page, '[role="dialog"]'))->toContain($sv ? 'Har du lånat mer?' : 'Have you borrowed more?', $sv ? '5 000,00 kr mer än prognosen' : 'SEK 5,000.00 more than the forecast');
    $page->type('#balance-borrowed', '4000');
    historyShot($page, 'borrowed', $width, $locale);
    expect($page->script(HISTORY_DIALOG_FITS))->toBeTrue();
    saveHistory($page, 'save-balance');

    // The rest is a correction, which has a column only now.
    waitForHistoryText($page, '[data-history-month="2026-12"] [data-column="corrections"]', $sv ? '+1 000,00' : '+SEK 1,000.00');
    expect(historyText($page, '[data-history-month="2026-12"] [data-column="new"]'))->toContain($sv ? '4 000,00 kr' : 'SEK 4,000.00');
})->with('history screens');

it('has what was borrowed when a balance is corrected', function (int $width): void {
    $car = PersonalHome::debt($this->sam, 'Billånet', from: '2026-11', plan: PersonalHome::plan('2026-11'));
    resolve(DebtEditor::class)->setBalance($car, PersonalHome::month('2026-12'), Money::of(2420000, 'SEK'), Money::of(400000, 'SEK'));
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts/'.$car->id), $width);
    $borrowed = fn (): mixed => $page->script("document.querySelector('#balance-borrowed')?.value");

    $page->click('[data-testid="new-balance"]');
    waitForHistory($page, "document.querySelector('#balance-amount')");
    $page->fill('#balance-month', '2026-12');
    $page->type('#balance-amount', '24300');
    waitForHistory($page, "document.querySelector('#balance-borrowed')");
    historyShot($page, 'borrowed-again', $width);
    expect($borrowed())->toBe('4000.00');

    // It is of that month alone.
    $page->fill('#balance-month', '2027-01');
    waitForHistory($page, "document.querySelector('#balance-borrowed')?.value === ''");
    $page->fill('#balance-month', '2026-12');
    waitForHistory($page, "document.querySelector('#balance-borrowed')?.value === '4000.00'");
    saveHistory($page, 'save-balance');
    waitForHistoryText($page, '[data-history-month="2026-12"] [data-column="corrections"]', '+1 100,00');

    expect($car->balances()->where('month', '2026-12-01')->sole()->borrowed_minor)->toBe(400000);
})->with([375, 1280]);

it('has what was borrowed on each loan when its balance is corrected', function (int $width): void {
    $debt = PersonalHome::collected($this->sam, from: '2026-10');
    $b = $debt->loans()->where('name', 'Lån B')->sole();
    resolve(LoanEditor::class)->setBalances($debt, PersonalHome::month('2026-12'), [$b->id => Money::of(2000000, 'SEK')], [$b->id => Money::of(300000, 'SEK')]);
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts/'.$debt->id), $width);

    $page->click('[data-testid="new-balance"]');
    waitForHistory($page, "document.querySelector('[data-balance=\"Lån B\"] input')");
    $page->fill('#loan-balances-month', '2026-12');
    $page->type('[data-balance="Lån A"] input', '45000');
    $page->type('[data-balance="Lån B"] input', '20100');
    waitForHistory($page, "document.querySelectorAll('[id$=\"-borrowed\"]').length === 2");
    historyShot($page, 'loan-borrowed-again', $width);
    expect($page->script("document.querySelector('[data-balance=\"Lån B\"] [id$=\"-borrowed\"]').value"))->toBe('3000.00')
        ->and($page->script("document.querySelector('[data-balance=\"Lån A\"] [id$=\"-borrowed\"]').value"))->toBe('');
    saveHistory($page, 'save-balances');
    waitForHistoryText($page, '[data-history-month="2026-12"] [data-column="new"]', '3 000,00 kr');

    expect($b->balances()->where('month', '2026-12-01')->sole()->borrowed_minor)->toBe(300000);
})->with([375, 1280]);

it('offers no older month than the earliest one allowed', function (): void {
    $car = PersonalHome::debt($this->sam, 'Billånet', from: '2017-02', plan: PersonalHome::plan('2017-02', 0));
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts/'.$car->id));
    $page->click('[data-testid="add-older"]');
    waitForHistory($page, "document.querySelector('#older-1-month')?.value === '2017-01'");
    $page->click('#older-add');
    waitForHistory($page, "document.querySelector('#older-2-month')?.value === '2016-12'");
    expect($page->script("document.querySelectorAll('#older-add').length"))->toBe(0);

    // With a row less there is one to add again.
    $page->click('[data-testid="older-row"]:nth-child(2) button');
    waitForHistory($page, "document.activeElement?.id === 'older-add'");
});

it('shows an ended card that still owes in every month', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $card = PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 500000, '2026-10', PersonalHome::plan('2026-10', 0, way: PaymentWay::Full), '18');
    paidThen($this->sam, $card, '2026-10', 500000);
    resolve(DebtEditor::class)->end($card, PersonalHome::month('2026-11'));
    paidThen($this->sam, $card, '2026-10', 300000);
    debtHistorySignIn($this, $this->sam, $locale);

    foreach (['/personal/debts', '/personal/debts/'.$card->id] as $path) {
        $page = historyPage(visit($path), $width);
        historyShot($page, $path === '/personal/debts' ? 'card-owes-all' : 'card-owes', $width, $locale);
        expect(historyText($page, '[data-testid="debt-history"]'))->toContain($sv ? 'Du är skyldig 2 000,00 kr' : 'You owe SEK 2,000.00')
            ->and(historyText($page, '[data-history-month="2026-12"]'))->toContain($sv ? '2 000,00 kr' : 'SEK 2,000.00')
            ->not->toContain($sv ? 'enligt plan' : 'by plan')
            ->and($page->script("document.querySelectorAll('[data-history-month]').length"))->toBe(3)
            ->and($page->script(HISTORY_FITS))->toBeTrue();
    }
})->with('history screens');

it('asks nothing of a card', function (): void {
    ['card' => $card] = historyDebts($this->sam);
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts/'.$card->id));
    historyShot($page, 'card', 375);
    $page->click('[data-testid="new-balance"]');
    waitForHistory($page, "document.querySelector('#balance-amount')");
    $page->type('#balance-amount', '99000');

    expect($page->script("document.querySelectorAll('#balance-borrowed').length"))->toBe(0);
});

it('shows a loan by itself, and what is asked about each', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $debt = PersonalHome::collected($this->sam, from: '2026-10');
    resolve(OlderBalances::class)->put($debt, ['2026-06' => Money::of(5800000, 'SEK'), '2026-08' => Money::of(5650000, 'SEK')]);
    debtHistorySignIn($this, $this->sam, $locale);
    $page = historyPage(visit('/personal/debts/'.$debt->id), $width);
    historyShot($page, 'collected', $width, $locale);
    expect(historyText($page, '[data-testid="older-note"]'))->toContain($sv ? 'se över de äldre saldona' : 'look over the older balances')
        ->and($page->script("document.querySelector('[data-testid=\"debt-history\"]').compareDocumentPosition(document.querySelector('[data-testid=\"debt-months\"]')) === Node.DOCUMENT_POSITION_FOLLOWING"))->toBeTrue();

    $whole = historyText($page, '[data-testid="history-headline"]');
    $page->click('#history-loan');
    $page->click('[role="option"]:has-text("Lån B")');
    waitForHistory($page, "!document.querySelector('[role=\"option\"]') && document.querySelector('[data-testid=\"history-headline\"]') && document.querySelectorAll('[data-history-older]').length === 0");
    historyShot($page, 'loan', $width, $locale);
    expect(historyText($page, '[data-testid="history-headline"]'))->not->toBe($whole)
        ->and($page->script("document.querySelectorAll('[data-history-month]').length"))->toBe(3)
        ->and($page->script(HISTORY_FITS))->toBeTrue();

    // It has no plan of its own to be above or below.
    expect(historyText($page, '[data-testid="history-sums"]'))->toContain($sv ? 'Ränta och avgifter' : 'Interest and fees')
        ->not->toContain($sv ? 'planen' : 'plan');

    // More is borrowed on one of the loans.
    $page->click('[data-testid="new-balance"]');
    waitForHistory($page, "document.querySelector('[data-balance=\"Lån B\"] input')");
    $page->type('[data-balance="Lån B"] input', '20000');
    waitForHistory($page, "document.querySelector('[data-balance=\"Lån B\"] [id$=\"-borrowed\"]')");
    $page->type('[data-balance="Lån B"] [id$="-borrowed"]', '3000');
    historyShot($page, 'loan-borrowed', $width, $locale);
    expect($page->script(HISTORY_DIALOG_FITS))->toBeTrue();
    saveHistory($page, 'save-balances');
    waitForHistoryText($page, '[data-history-month="2026-12"] [data-column="new"]', $sv ? '3 000,00 kr' : 'SEK 3,000.00');

    // Whether a loan was new is changed with its name, and refused while there are older balances.
    $page->click('[data-loan="Lån B"] [data-testid="loan-actions"]');
    $page->click('[data-testid="loan-rename"]');
    waitForHistory($page, "document.querySelector('#loan-is-new')");
    $page->click('#loan-is-new');
    $page->click('[data-testid="save-loan-name"]');
    waitForHistory($page, "document.querySelector('#loan-is-new-error').innerText.trim() !== ''");
    historyShot($page, 'loan-is-new', $width, $locale);
    $page->click('#loan-is-new');
    saveHistory($page, 'save-loan-name');
    expect($debt->loans()->where('name', 'Lån B')->sole()->is_new)->toBeFalse();

    $page->click('[data-testid="add-older"]');
    waitForHistoryText($page, '[data-testid="older-of"]', 'Lån A, Lån B');
    historyShot($page, 'older-collected', $width, $locale);
    expect($page->script(HISTORY_DIALOG_FITS))->toBeTrue();
})->with('history screens');

it('asks of each new loan whether it is new, but not of one that comes with a move', function (int $width): void {
    PersonalHome::debt($this->sam, 'Billånet');
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts'), $width);
    $page->click('[data-testid="add-debt"]');
    $page->click('[data-testid="kind-collected"]');
    waitForHistory($page, "document.querySelector('#collected-loan-1-is-new')");
    $page->type('#collected-name', 'Samlingslånet');
    $page->type('#collected-loan-1-name', 'Lån A');
    $page->type('#collected-loan-1-balance', '40000');
    $page->type('#collected-loan-1-percent', '14');
    $page->click('#collected-loan-1-is-new');
    $page->type('#collected-plan-amount', '1800');
    historyShot($page, 'collected-is-new', $width);
    expect($page->script(HISTORY_DIALOG_FITS))->toBeTrue();
    saveHistory($page, 'save-collected');
    waitForHistory($page, "document.querySelector('[data-debt=\"Samlingslånet\"]')");

    expect(PersonalDebt::query()->where('name', 'Samlingslånet')->sole()->loans()->sole()->is_new)->toBeTrue();
})->with([375, 1280]);

it('does not ask whether the only loan is new when a debt moves to it', function (int $width): void {
    PersonalHome::debt($this->sam, 'Soffan', from: '2026-10', plan: PersonalHome::plan('2026-10'));
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts'), $width);
    $page->click('[data-testid="add-debt"]');
    $page->click('[data-testid="kind-collected"]');
    waitForHistory($page, "document.querySelector('#collected-loan-1-is-new')");
    $page->click('[data-testid="another-loan"]');
    waitForHistory($page, "document.querySelector('#collected-loan-2-is-new')");
    $page->click('[data-move="Soffan"]');
    waitForHistory($page, "document.querySelector('#collected-move-loan-1')");
    // The first did not come from there, so it may be new. When it is the only one left it is what the debt became.
    $page->click('#collected-move-loan-1');
    waitForHistory($page, "document.querySelector('#collected-loan-1-is-new') && !document.querySelector('#collected-loan-2-is-new')");
    $page->click('[aria-label="Ta bort Lån 2"]');
    waitForHistory($page, "document.querySelectorAll('[data-testid=\"loan-row\"]').length === 1");

    expect($page->script("document.querySelectorAll('#collected-loan-1-is-new').length"))->toBe(0);
})->with([375, 1280]);

it('shows someone else the history, with nothing to change', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    ['car' => $car] = historyDebts($this->sam);
    resolve(OlderBalances::class)->put($car, ['2026-05' => Money::of(6500000, 'SEK')]);
    $collected = PersonalHome::collected($this->sam);
    resolve(PersonalShares::class)->set($this->sam, $this->kim, ShareLevel::All);
    debtHistorySignIn($this, $this->kim, $locale);
    $shared = "/personal/shared/{$this->sam->id}/debts";

    $page = historyPage(visit($shared), $width);
    historyShot($page, 'shared', $width, $locale);
    expect(historyText($page, '[data-testid="history-headline"]'))->toStartWith($sv ? 'Sam är skyldig ' : 'Sam owes ');

    $page = historyPage(visit("{$shared}/{$car->id}"), $width);
    expect($page->script("document.querySelectorAll('[data-history-older]').length"))->toBe(1)
        ->and($page->script("document.querySelectorAll('[data-testid=\"debt-history\"] button, [data-testid=\"older-note\"], [data-testid=\"no-older\"]').length"))->toBe(0);

    // Loans that start next month have no history yet.
    $page = historyPage(visit("{$shared}/{$collected->id}"), $width, '[data-testid="history-begins"]');
    historyShot($page, 'begins', $width, $locale);
    expect(historyText($page, '[data-testid="history-begins"]'))->toContain($sv ? 'Den börjar i januari 2027' : 'It begins in January 2027');
    $page->click('#history-loan');
    $page->click('[role="option"]:has-text("Lån A")');
    waitForHistory($page, "!document.querySelector('[role=\"option\"]') && !document.querySelector('[data-testid=\"history-skeleton\"]')");
    expect(historyText($page))->toContain($sv ? 'Den börjar i januari 2027' : 'It begins in January 2027');
})->with('history screens');

it('names what is not in the present figure', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    PersonalHome::debt($this->sam, 'Billånet', from: '2026-10', plan: PersonalHome::plan('2026-10'));
    PersonalHome::debt($this->sam, 'Kreditkort', DebtKind::Card, 500000, '2027-01', PersonalHome::plan('2027-01', 50000), '18');
    debtHistorySignIn($this, $this->sam, $locale);
    $page = historyPage(visit('/personal/debts'), $width);
    historyShot($page, 'without', $width, $locale);

    expect(historyText($page, '[data-testid="history-headline"]'))->toEndWith($sv ? 'Utan Kreditkort.' : 'Without Kreditkort.')
        ->and(historyText($page, '[data-testid="line-chart-marks"]'))->toContain($sv ? 'Kreditkort kommer med' : 'Kreditkort is included from here');
})->with('history screens');

it('has a dash where a rate is missing, and says which currency', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    PersonalHome::debt($this->sam, 'Billånet', from: '2026-10', plan: PersonalHome::plan('2026-10'));
    $foreign = PersonalHome::debt($this->sam, 'Sommarhuset', from: '2026-11', plan: PersonalHome::plan('2026-11'), currency: 'EUR');
    debtHistorySignIn($this, $this->sam, $locale);
    $page = historyPage(visit('/personal/debts'), $width);
    historyShot($page, 'no-rate', $width, $locale);

    expect(historyText($page, '[data-testid="history-headline"]'))->toBe('–')
        ->and(historyText($page, '[data-testid="history-reason"]'))->toBe($sv ? 'Växelkurs saknas för EUR.' : 'An exchange rate is missing for EUR.')
        ->and(historyText($page, '[data-testid="history-sums"]'))->toContain('–')
        ->and(historyText($page))->not->toContain('0,00 kr')
        ->and($page->script("document.querySelectorAll('[data-testid=\"history-table\"], [data-testid=\"debt-history\"] [role=\"img\"]').length"))->toBe(0);

    // The debt by itself is in its own currency.
    $page = historyPage(visit('/personal/debts/'.$foreign->id), $width);
    expect($page->script("document.querySelectorAll('[data-history-month]').length"))->toBe(2);
})->with('history screens');

it('has the months when only a debt that is to come lacks a rate', function (): void {
    PersonalHome::debt($this->sam, 'Billånet', from: '2026-10', plan: PersonalHome::plan('2026-10'));
    PersonalHome::debt($this->sam, 'Sommarhuset', from: '2027-02', plan: PersonalHome::plan('2027-02'), currency: 'EUR');
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts'));
    historyShot($page, 'no-line', 375);

    expect(historyText($page, '[data-testid="history-headline"]'))->toStartWith('Du är skyldig')->toEndWith('Utan Sommarhuset.')
        ->and(historyText($page, '[data-testid="history-reason"]'))->toBe('Växelkurs saknas för EUR.')
        ->and($page->script("document.querySelectorAll('[data-history-month]').length"))->toBe(3)
        ->and($page->script("document.querySelectorAll('[data-testid=\"history-line\"]').length"))->toBe(0);
});

it('shows a first month, what is paid off and what was paid too much', function (int $width): void {
    $car = PersonalHome::debt($this->sam, 'Billånet');
    $sofa = PersonalHome::debt($this->sam, 'Soffan', DebtKind::Instalment, 90000, '2026-09', PersonalHome::plan('2026-09', 50000), '0');
    paidThen($this->sam, $sofa, '2026-09', 50000);
    paidThen($this->sam, $sofa, '2026-10', 60000);
    debtHistorySignIn($this, $this->sam);

    // One month is a dot, and is seen.
    $page = historyPage(visit('/personal/debts/'.$car->id), $width);
    historyShot($page, 'first-month', $width);
    expect($page->script("document.querySelectorAll('[data-history-month]').length"))->toBe(1);

    $page = historyPage(visit('/personal/debts/'.$sofa->id), $width);
    historyShot($page, 'paid-off', $width);
    expect(historyText($page, '[data-testid="history-headline"]'))->toStartWith('Du är skyldig 0,00 kr')
        ->and(historyText($page, '[data-testid="history-notes"]'))->toBe('Betalt för mycket: 200,00 kr');

    // Among all debts it says which.
    $page = historyPage(visit('/personal/debts'), $width);
    historyShot($page, 'paid-too-much', $width);
    expect(historyText($page, '[data-testid="history-notes"]'))->toBe('Betalt för mycket: Soffan 200,00 kr');
})->with([375, 1280]);

it('takes older balances of a debt that has moved, too', function (int $width): void {
    $car = PersonalHome::debt($this->sam, 'Billånet', from: '2026-10', plan: PersonalHome::plan('2026-10'));
    PersonalHome::collected($this->sam, [PersonalHome::loan(cameWithMove: true)], moves: [$car]);
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts/'.$car->id), $width);

    $page->click('[data-testid="add-older"]');
    waitForHistory($page, "document.activeElement?.id === 'older-1-amount'");
    $page->type('#older-1-amount', '21000');
    saveHistory($page, 'save-older');
    waitForHistory($page, "document.querySelector('[data-history-older=\"2026-09\"]')");
    historyShot($page, 'moved', $width);
    $page->click('[aria-label="Ta bort det äldre saldot för september 2026"]');
    waitForHistory($page, "document.querySelector('[data-testid=\"confirm-delete\"]')");
    $page->click('[data-testid="confirm-delete"]');
    waitForHistory($page, "document.querySelectorAll('[data-history-older]').length === 0");

    expect($car->olderBalances()->count())->toBe(0);
})->with([375, 1280]);

it('changes no rows while older balances are saved', function (): void {
    $car = PersonalHome::debt($this->sam, 'Billånet', from: '2026-10', plan: PersonalHome::plan('2026-10'));
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts/'.$car->id));
    $page->click('[data-testid="add-older"]');
    waitForHistory($page, "document.querySelector('#older-1-amount')");
    $page->click('#older-add');
    $page->type('#older-1-amount', '21000');
    $page->type('#older-2-amount', '22000');
    $page->script(<<<'JS'
        (() => {
            const send = XMLHttpRequest.prototype.send;
            XMLHttpRequest.prototype.send = function (...rest) {
                window.answer = () => {
                    XMLHttpRequest.prototype.send = send;
                    send.apply(this, rest);
                };
            };
        })()
        JS);
    $page->click('[data-testid="save-older"]');
    waitForHistory($page, 'window.answer');
    expect($page->script("[...document.querySelectorAll('#older-add, [data-testid=\"older-row\"] button')].map((button) => button.disabled)"))->toBe([true, true, true]);

    $page->script('window.answer()');
    waitForHistory($page, "document.querySelectorAll('[data-history-older]').length === 2");
    expect($car->olderBalances()->count())->toBe(2);
});

it('has no history without debts', function (): void {
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts'), 375, '[data-testid="no-debts"]');

    expect($page->script("document.querySelectorAll('[data-testid=\"debt-history\"]').length"))->toBe(0);
});

it('can be read again when it failed', function (int $width, string $locale): void {
    $sv = $locale === 'sv';
    $car = PersonalHome::debt($this->sam, 'Billånet', from: '2026-10', plan: PersonalHome::plan('2026-10'));
    resolve(OlderBalances::class)->put($car, ['2026-09' => Money::of(2100000, 'SEK')]);
    $older = function () use (&$page): string {
        $page->click('[data-testid="add-older"]');
        waitForHistory($page, "document.querySelector('#older-1-month')");
        $month = (string) $page->script("document.querySelector('#older-1-month').value");
        $page->keys('#older-1-amount', 'Escape');
        waitForHistory($page, "!document.querySelector('[role=\"dialog\"]')");

        return $month;
    };
    $fails = true;
    DB::listen(function (QueryExecuted $query) use (&$fails): void {
        throw_if($fails && str_contains($query->sql, 'personal_debt_older_balances'), RuntimeException::class, 'Broken on purpose.');
    });
    debtHistorySignIn($this, $this->sam, $locale);
    $page = visit('/personal/debts/'.$car->id)->resize($width, 812);
    waitForHistory($page, "document.querySelector('[data-testid=\"history-failed\"]')");
    historyShot($page, 'failed', $width, $locale);
    // The rest of the page is there.
    expect(historyText($page, '[data-testid="history-failed"]'))->toBe($sv ? 'Det gick inte att läsa in historiken. Försök igen' : 'The history could not be read. Try again')
        ->and(historyText($page, '[data-testid="left"]'))->not->toBe('');

    // Which months are entered is not known, so none is suggested.
    expect($older())->toBe('');

    $fails = false;
    $page->click('[data-testid="history-retry"]');
    waitForHistory($page, "document.querySelector('[data-testid=\"history-headline\"]')");

    // Nothing answers: the same is said, and not the figures from before.
    $page->script(<<<'JS'
        (() => {
            const setHeader = XMLHttpRequest.prototype.setRequestHeader;
            const send = XMLHttpRequest.prototype.send;
            XMLHttpRequest.prototype.setRequestHeader = function (name, value) {
                this.isHistory ||= name.toLowerCase() === 'x-inertia-partial-data' && value === 'history';
                setHeader.call(this, name, value);
            };
            XMLHttpRequest.prototype.send = function (...rest) {
                this.isHistory && !window.answers ? this.dispatchEvent(new ProgressEvent('error')) : send.apply(this, rest);
            };
        })()
        JS);
    $page->click('[data-testid="new-balance"]');
    waitForHistory($page, "document.querySelector('#balance-amount')");
    $page->type('#balance-amount', '15000');
    saveHistory($page, 'save-balance');
    waitForHistory($page, "document.querySelector('[data-testid=\"history-failed\"]')");
    // It is still known which months are entered.
    expect($older())->toBe('2026-08');
    $page->script('window.answers = true');
    $page->click('[data-testid="history-retry"]');
    waitForHistory($page, "document.querySelector('[data-testid=\"history-headline\"]')");
})->with([[375, 'sv'], [1280, 'en']]);

it('can be read in the dark', function (int $width): void {
    ['car' => $car] = historyDebts($this->sam);
    resolve(OlderBalances::class)->put($car, ['2026-05' => Money::of(6500000, 'SEK'), '2026-03' => Money::of(6900000, 'SEK')]);
    debtHistorySignIn($this, $this->sam);
    $page = historyPage(visit('/personal/debts')->inDarkMode(), $width);
    historyShot($page, 'all-dark', $width);
    $page = historyPage(visit('/personal/debts/'.$car->id)->inDarkMode(), $width);
    historyShot($page, 'debt-dark', $width);

    expect($page->script("document.documentElement.classList.contains('dark')"))->toBeTrue();
})->with([375, 1280]);
