<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Models\User;
use App\Money\Money;
use App\Personal\PaymentDirection;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalShare;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Tests\Support\PersonalHome;

/*
 * The personal pages on a phone and on a wide screen, in both languages: what they say, that they fit, and that nothing on
 * the pages of someone else changes anything.
 */

const PERSONAL_FITS = 'document.documentElement.scrollWidth <= window.innerWidth';

/** The buttons in the page itself, besides the one that folds the menu and those that only sort what is shown. */
const PERSONAL_BUTTONS = "[...document.querySelectorAll('main button:not([data-sidebar], [data-testid=\"sorting\"] *), main input, main form')].length";

const PERSONAL_DIALOG_FITS = <<<'JS'
    (() => {
        const dialog = document.querySelector('[role="dialog"]');
        const box = dialog.getBoundingClientRect();

        return box.left >= 0 && box.right <= window.innerWidth && dialog.scrollWidth <= dialog.clientWidth;
    })()
    JS;

dataset('screens', [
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
    $this->robin = $this->home->robin;
});

/** Payments, a pay and an open December for someone. */
function personalMonth(User $owner): PersonalMonth
{
    PersonalHome::pay($owner, 3000000);
    PersonalHome::payment($owner, 'Mobil', 29900, comment: 'Avbetalning', lastMonth: '2027-03');
    PersonalHome::payment($owner, 'Gym', 30000);
    PersonalHome::payment($owner, 'Bilförsäkring', 240000, '2026-03', PaymentInterval::Year, comment: 'Halvförsäkring, jämför priset innan den förnyas');

    return resolve(PersonalMonthEditor::class)->open($owner, PersonalHome::month('2026-12'));
}

function personalSignIn(mixed $test, User $user, string $locale = 'sv'): void
{
    User::query()->update(['locale' => $locale]);
    $test->actingAs($user->refresh())->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()]);
}

/** The page at a width, once it is drawn. */
function personalPage(mixed $visit, int $width = 375): mixed
{
    $page = $visit->resize($width, 812)->assertNoSmoke();
    $page->script(pageRenderedScript());

    return $page;
}

/** The text of an element with ordinary spaces, or of the whole page. */
function personalText(mixed $page, string $selector = 'main'): string
{
    return (string) $page->script('document.querySelector('.json_encode($selector, JSON_THROW_ON_ERROR).').innerText.replace(/\s+/g, " ").trim()');
}

function personalShot(mixed $page, string $name, int $width, string $locale = 'sv'): void
{
    // Without the fade of a dialog or a menu.
    $page->script(waitUntilScript('document.getAnimations().every((animation) => animation.playState !== "running")'));
    // The whole page, but a dialog as it is seen: it covers the screen and no more.
    $page->screenshot(! $page->script("document.querySelector('[role=\"dialog\"]') !== null"), "personal-{$name}-{$width}-{$locale}");
}

function waitForPersonal(mixed $page, string $condition): void
{
    $page->script(waitUntilScript($condition));
}

/** The focus is in an element once it is known where the page went after a change. */
function waitForPersonalFocus(mixed $page, string $selector): void
{
    waitForPersonal($page, 'document.activeElement === document.querySelector('.json_encode($selector, JSON_THROW_ON_ERROR).')');
}

/** Whether all of an element is on the screen and nothing lies over it. */
function personalIsSeen(mixed $page, string $selector): bool
{
    $selector = json_encode($selector, JSON_THROW_ON_ERROR);

    return (bool) $page->script(<<<JS
        (() => {
            const element = [...document.querySelectorAll({$selector})].find((found) => found.innerText.trim() !== '');
            const box = element.getBoundingClientRect();

            return box.top >= 0 && box.bottom <= window.innerHeight
                && element.contains(document.elementFromPoint(box.left + 5, box.top + box.height / 2));
        })()
        JS);
}

it('explains the page before the start and opens the month when it is chosen', function (int $width, string $locale): void {
    personalSignIn($this, $this->kim, $locale);
    $page = personalPage(visit('/personal/months'), $width);
    personalShot($page, 'start', $width, $locale);

    expect(personalText($page, '[data-testid="start"]'))->toContain($locale === 'sv' ? 'Kom igång' : 'Get started')
        ->and($page->script(PERSONAL_FITS))->toBeTrue()
        ->and(PersonalMonth::query()->count())->toBe(0);

    $page->click('[data-testid="get-started"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"month-figures\"]')");

    expect(PersonalMonth::query()->sole()->user_id)->toBe($this->kim->id)
        ->and($page->script('document.activeElement.tagName'))->toBe('H1');
})->with('screens');

it('shows what is left, the lines and the coming months', function (int $width, string $locale): void {
    personalMonth($this->sam);

    personalSignIn($this, $this->sam, $locale);
    $page = personalPage(visit('/personal/months'), $width);
    personalShot($page, 'month', $width, $locale);

    // 30 000 less 10 958,30, 299 and 300; the insurance is 200 a month.
    [$left, $spread] = $locale === 'sv' ? ['18 442,70 kr', '18 242,70 kr'] : ['SEK 18,442.70', 'SEK 18,242.70'];

    expect(personalText($page, '[data-testid="left"]'))->toBe($left)
        ->and(personalText($page, '[data-testid="spread"]'))->toBe($spread)
        ->and($page->script("document.querySelectorAll('[data-testid=\"lines-out\"] li').length"))->toBe(3)
        ->and($page->script("[...document.querySelectorAll('[data-testid=\"coming\"] td[data-month]')].length"))->toBe(12)
        ->and(personalText($page, 'td[data-others="2027-03"]'))->toContain('Bilförsäkring', '2')
        ->and(personalText($page, 'td[data-others="2027-02"]'))->toBe('')
        ->and($page->script(PERSONAL_FITS))->toBeTrue()
        // The coming months scroll in their own box, with what each row is in view.
        ->and($page->script("(() => { const box = document.querySelector('[data-testid=\"coming-box\"]'); return box.scrollWidth > box.clientWidth; })()"))->toBeTrue()
        ->and($page->script(firstColumnStaysScript()))->toBe([])
        // Its words are not broken into letters.
        ->and($page->script("document.querySelector('[data-testid=\"coming\"] tbody th').getBoundingClientRect().height"))->toBeLessThan(60);

    if ($locale === 'sv') {
        expect(personalText($page))->toContain('Kvar i december', 'Med årsavgifter utslagna', 'Före mat och andra vardagsutgifter')
            ->and(personalText($page, '[data-line="Mobil"]'))->toContain('Avbetalning · sista betalning mars 2027', '299,00 kr', 'faktiskt: –')
            ->and(personalText($page, '[data-kind="household"]'))->toContain('Hushållet', '10 958,30 kr', 'hushållet har inte öppnat månaden');
    }
})->with('screens');

it('corrects a line in another currency with the amount of the bank', function (int $width, string $locale): void {
    PersonalHome::euro('2026-12-01', '11');
    PersonalHome::euro('2026-12-17', '11');
    PersonalHome::payment($this->sam, 'Musiktjänst', 10000, currency: 'EUR');
    personalMonth($this->sam);

    personalSignIn($this, $this->sam, $locale);
    $page = personalPage(visit('/personal/months'), $width);
    expect(personalText($page, '[data-line="Musiktjänst"] [data-testid="line-amount"]'))->toContain($locale === 'sv' ? '1 100,00 kr' : '1,100.00');

    $page->click('[data-line="Musiktjänst"] [data-testid="edit-line"]');
    waitForPersonal($page, "document.querySelector('#personal-actual')");
    $page->type('#personal-actual', $locale === 'sv' ? '1 149,50' : '1149.50');
    $page->click('#personal-actual-currency');
    $page->click('[role="option"]:has-text("SEK")');
    $page->type('#personal-note', 'Dyrare kurs');
    personalShot($page, 'line-dialog', $width, $locale);
    expect($page->script(PERSONAL_DIALOG_FITS))->toBeTrue();

    $page->click('[data-testid="save-line"]');
    waitForPersonal($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-line=\"Musiktjänst\"] [data-testid=\"line-note\"]')");
    personalShot($page, 'corrected', $width, $locale);

    expect(personalText($page, '[data-line="Musiktjänst"] [data-testid="line-amount"]'))->toContain($locale === 'sv' ? '1 149,50 kr' : '1,149.50')
        ->and(personalText($page, '[data-line="Musiktjänst"]'))->toContain('Dyrare kurs', '100')
        ->and($page->script(PERSONAL_FITS))->toBeTrue();
})->with('screens');

it('asks once more before it closes, and shows the closed month', function (int $width, string $locale): void {
    personalMonth($this->sam);

    personalSignIn($this, $this->sam, $locale);
    $page = personalPage(visit('/personal/months'), $width);
    $page->click('[data-testid="close-month"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"confirm-close\"]')");
    personalShot($page, 'close-question', $width, $locale);

    expect(personalText($page, '[role="dialog"]'))->toContain($locale === 'sv' ? 'Hushållet har inte öppnat månaden' : 'The household has not opened the month')
        ->and($page->script(PERSONAL_DIALOG_FITS))->toBeTrue()
        ->and(PersonalMonth::query()->sole()->status->value)->toBe('open');

    $page->click('[data-testid="confirm-close"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"reopen-month\"]') && !document.querySelector('[role=\"dialog\"]')");
    waitForPersonal($page, "document.activeElement.tagName === 'H1'");
    personalShot($page, 'closed', $width, $locale);

    expect(personalText($page, '[data-testid="month-status"]'))->toBe($locale === 'sv' ? 'Stängd' : 'Closed')
        ->and($page->script("document.querySelectorAll('[data-testid=\"edit-line\"], [data-testid=\"add-line\"]').length"))->toBe(0);
})->with('screens');

it('asks after a refusal, and leaves nothing of it on the closed month', function (int $width): void {
    $household = resolve(MonthCloser::class)->close(resolve(MonthOpener::class)->open($this->home->household->refresh(), PersonalHome::month('2026-12')), $this->sam);
    personalMonth($this->sam);

    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/months'), $width);
    // Reopened somewhere else after the page was read, which still takes the part for one that cannot change.
    resolve(MonthCloser::class)->reopen($household);
    $page->click('[data-testid="close-month"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"confirm-close\"]')");

    expect(personalText($page, '[role="dialog"]'))->toContain('Hushållets månad är fortfarande öppen')
        ->and($page->script("document.querySelectorAll('[data-testid=\"api-action-alert\"]').length"))->toBe(0);

    $page->click('[data-testid="confirm-close"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"reopen-month\"]') && !document.querySelector('[role=\"dialog\"]')");
    waitForPersonalFocus($page, 'h1');

    expect($page->script("document.querySelectorAll('[data-testid=\"api-action-alert\"]').length"))->toBe(0);
})->with([375, 1280]);

it('takes the refusal away once the line it was about is corrected', function (): void {
    resolve(MonthCloser::class)->close(resolve(MonthOpener::class)->open($this->home->household->refresh(), PersonalHome::month('2026-12')), $this->sam);
    PersonalHome::payment($this->sam, 'Musiktjänst', 1000, currency: 'EUR');
    personalMonth($this->sam);

    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/months'));
    $page->click('[data-testid="close-month"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"api-action-alert\"]')");
    expect(personalText($page, '[data-testid="api-action-alert"]'))->toContain('växelkurs');

    $page->click('[data-line="Musiktjänst"] [data-testid="edit-line"]');
    waitForPersonal($page, "document.querySelector('#personal-actual')");
    $page->type('#personal-actual', '115');
    $page->click('#personal-actual-currency');
    $page->click('[role="option"]:has-text("SEK")');
    $page->click('[data-testid="save-line"]');
    waitForPersonal($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-line=\"Musiktjänst\"]').innerText.includes('115,00')");

    expect($page->script("document.querySelectorAll('[data-testid=\"api-action-alert\"]').length"))->toBe(0);
});

it('says when the part of the household has changed since', function (int $width): void {
    resolve(PersonalMonthEditor::class)->close(personalMonth($this->sam), confirmed: true);
    PersonalHome::cost($this->home->household, 100000);

    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/months'), $width);
    personalShot($page, 'household-changed', $width);

    expect(personalText($page, '[data-testid="changed"]'))->toContain('Hushållets del är inte längre densamma', 'Öppna månaden igen')
        ->and($page->script(PERSONAL_FITS))->toBeTrue();
})->with([375, 1280]);

it('tells apart what is not known', function (int $width): void {
    $this->robin->contributions()->sole()->update(['kind' => ContributionKind::Share, 'amount_minor' => null]);
    PersonalHome::payment($this->robin, 'Musiktjänst', 1000, currency: 'EUR');
    $gym = PersonalHome::payment($this->robin, 'Gym', 30000);
    $month = resolve(PersonalMonthEditor::class)->open($this->robin, PersonalHome::month('2026-12'));
    resolve(PersonalMonthEditor::class)->setLine($month->lines()->whereBelongsTo($gym, 'payment')->sole(), null, 'Fråga om återbetalning');
    resolve(PaymentEditor::class)->change($gym, ['last_month' => PersonalHome::month('2026-11')]);

    personalSignIn($this, $this->robin);
    $page = personalPage(visit('/personal/months'), $width);
    personalShot($page, 'unknown', $width);

    expect(personalText($page, '[data-testid="left"]'))->toBe('–')
        ->and(personalText($page, '[data-reason="pay"]'))->toContain('Ange din lön')
        // The month of the household, without a reason or a way to it.
        ->and(personalText($page, '[data-reason="household"]'))->toBe('Hushållets del: månaden är inte klar än.')
        ->and($page->script("document.querySelectorAll('[data-kind=\"household\"] a').length"))->toBe(0)
        ->and(personalText($page, '[data-reason="rate"]'))->toBe('Växelkurs saknas för Musiktjänst.')
        ->and(personalText($page, '[data-line="Gym"]'))->toContain('Förfaller inte den här månaden', 'Fråga om återbetalning')->not->toContain('Växelkurs')
        ->and($page->script(PERSONAL_FITS))->toBeTrue();

    $page->click('[data-line="Gym"] [data-testid="edit-line"]');
    waitForPersonal($page, "document.querySelector('#personal-actual')");
    personalShot($page, 'line-dialog-not-due', $width);
    expect(personalText($page, '[role="dialog"]'))->toContain('bara ett faktiskt belopp räknas', 'försvinner raden')->not->toContain('räkna med det planerade');
    $page->keys('#personal-actual', 'Escape');
    waitForPersonal($page, "!document.querySelector('[role=\"dialog\"]')");

    $page->click('[data-line="Gym"] [data-testid="remove-line"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"confirm-delete\"]')");
    $page->click('[data-testid="confirm-delete"]');
    waitForPersonal($page, "!document.querySelector('[data-line=\"Gym\"]') && !document.querySelector('[role=\"dialog\"]')");
    waitForPersonalFocus($page, 'h1');
})->with([375, 1280]);

it('says that the part of the household is incomplete, and where the pay comes from', function (int $width): void {
    $power = PersonalHome::cost($this->home->household, 0);
    $power->forceFill(['utility_kind' => 'electricity'])->saveQuietly();
    $power->versions()->update(['amount_minor' => null]);
    resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));

    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/months'), $width);
    personalShot($page, 'incomplete', $width);

    // The 40 000 of the household less 10 958,30: what is incomplete still counts.
    expect(personalText($page, '[data-testid="left"]'))->toBe('29 041,70 kr')
        ->and(personalText($page, '[data-kind="household"]'))->toContain('Ofullständigt: en del av hushållets kostnader är inte känd än')
        ->and(personalText($page, 'td[data-month="2027-01"]'))->toContain('Ofullständig')
        ->and(personalText($page, '[data-kind="pay"]'))->toContain('från hushållets inkomst', '40 000,00 kr')
        ->and($page->script(PERSONAL_FITS))->toBeTrue();
})->with([375, 1280]);

it('writes a shortfall as one', function (int $width): void {
    PersonalHome::pay($this->sam, 1000000);
    resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));

    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/months'), $width);
    personalShot($page, 'shortfall', $width);

    expect(personalText($page, '[data-testid="left"]'))->toBe('−958,30 kr')
        ->and(personalText($page, '[data-testid="shortfall"]'))->toBe('Underskott: mer går ut än vad som kommer in.');
})->with([375, 1280]);

it('shows a month that was missed and opens it', function (int $width): void {
    personalMonth($this->sam);
    $this->travelTo('2027-02-10 10:00:00');

    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/months/2027-01'), $width);
    personalShot($page, 'planned', $width);

    expect(personalText($page, '[data-testid="month-status"]'))->toBe('Planerad')
        ->and($page->script("document.querySelectorAll('[data-testid=\"previous-month\"], [data-testid=\"next-month\"]').length"))->toBe(2)
        ->and($page->script("document.querySelector('[data-testid=\"coming\"]')"))->toBeNull();

    $page->click('[data-testid="open-month"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"close-month\"]')");
    $page->click('[data-testid="previous-month"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"month-name\"]').innerText === 'December 2026' || document.querySelector('[data-testid=\"month-name\"]').innerText === 'december 2026'");
})->with([375, 1280]);

it('adds money in for this month only', function (int $width): void {
    personalMonth($this->sam);

    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/months'), $width);
    $page->click('[data-testid="add-line"]');
    waitForPersonal($page, "document.querySelector('#one-off-name')");
    $page->type('#one-off-name', 'Present från Alex')->type('#one-off-amount', '450');
    personalShot($page, 'one-off-dialog', $width);
    expect($page->script(PERSONAL_DIALOG_FITS))->toBeTrue();

    $page->click('[data-testid="save-one-off"]');
    waitForPersonal($page, "document.querySelector('[data-line=\"Present från Alex\"]')");

    expect(personalText($page, '[data-testid="left"]'))->toBe('18 892,70 kr');

    // It can be removed where it is changed.
    $page->click('[data-line="Present från Alex"] [data-testid="edit-line"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"delete-line\"]')");
    $page->click('[data-testid="delete-line"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"confirm-delete\"]')");
    $page->click('[data-testid="confirm-delete"]');
    waitForPersonal($page, "!document.querySelector('[data-line=\"Present från Alex\"]') && !document.querySelector('[role=\"dialog\"]')");
    waitForPersonalFocus($page, 'h1');

    expect(personalText($page, '[data-testid="left"]'))->toBe('18 442,70 kr');
})->with([375, 1280]);

it('shows the payments and adds one', function (int $width, string $locale): void {
    personalMonth($this->sam);
    PersonalHome::payment($this->sam, 'Barnbidrag', 125000, direction: PaymentDirection::In);

    personalSignIn($this, $this->sam, $locale);
    $page = personalPage(visit('/personal/payments'), $width);
    personalShot($page, 'payments', $width, $locale);

    expect(personalText($page, '[data-payment="Mobil"]'))->toContain('Avbetalning', $locale === 'sv' ? 'sista betalning mars 2027' : 'last payment March 2027')
        ->and($page->script(PERSONAL_FITS))->toBeTrue();

    $page->click('[data-testid="add-payment"]');
    waitForPersonal($page, "document.querySelector('#payment-name')");
    $page->type('#payment-name', 'Streaming')->type('#payment-amount', '129');
    personalShot($page, 'payment-dialog', $width, $locale);
    expect($page->script(PERSONAL_DIALOG_FITS))->toBeTrue()
        // Off until it is chosen.
        ->and($page->script("document.querySelector('#payment-shared').getAttribute('aria-checked')"))->toBe('false');

    $page->click('[data-testid="save-payment"]');
    waitForPersonal($page, "document.querySelector('[data-payment=\"Streaming\"]')");

    expect($this->sam->personalPayments()->where('shared', true)->exists())->toBeFalse();
})->with('screens');

it('sorts the payments and the lines of a month, and remembers how', function (int $width): void {
    personalMonth($this->sam);
    $order = fn (mixed $page, string $attribute): array => $page->script("[...document.querySelectorAll('[{$attribute}]')].map((row) => row.getAttribute('{$attribute}'))");

    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/payments'), $width);

    expect($order($page, 'data-payment'))->toBe(['Mobil', 'Gym', 'Bilförsäkring']);

    $page->click('[data-testid="sort-by"]');
    $page->click('[role="option"]:has-text("Namn")');
    waitForPersonal($page, "document.querySelector('[data-payment]').dataset.payment === 'Bilförsäkring'");
    personalShot($page, 'payments-sorted', $width);

    expect($order($page, 'data-payment'))->toBe(['Bilförsäkring', 'Gym', 'Mobil'])
        ->and($page->script(PERSONAL_FITS))->toBeTrue();

    $page->click('[data-testid="sort-direction"]');
    waitForPersonal($page, "document.querySelector('[data-payment]').dataset.payment === 'Mobil'");
    $page->script('window.location.reload()');
    waitForPersonal($page, "document.querySelector('[data-payment]')");

    expect($order($page, 'data-payment'))->toBe(['Mobil', 'Gym', 'Bilförsäkring'])
        ->and(personalText($page, '[data-testid="sort-by"]'))->toBe('Namn');

    // The lines of a month have a choice of their own, and the household stays on top.
    $page = personalPage($page->navigate('/personal/months'), $width);

    expect($order($page, 'data-line'))->toBe(['Lön', 'Hushållet', 'Mobil', 'Gym']);

    $page->click('[data-testid="sort-by"]');
    $page->click('[role="option"]:has-text("Belopp")');
    waitForPersonal($page, "document.querySelectorAll('[data-line]')[2].dataset.line === 'Gym'");
    personalShot($page, 'month-sorted', $width);

    expect($order($page, 'data-line'))->toBe(['Lön', 'Hushållet', 'Gym', 'Mobil'])
        ->and($page->script(PERSONAL_FITS))->toBeTrue();
})->with([375, 1280]);

it('suggests the next due month for a price and says when another moves the payments', function (int $width): void {
    personalMonth($this->sam);

    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/payments'), $width);
    $page->click('[data-payment="Bilförsäkring"] [data-testid="new-price"]');
    waitForPersonal($page, "document.querySelector('#price-from')");

    expect($page->script("document.querySelector('#price-from').value"))->toBe('2027-03')
        ->and($page->script("document.querySelector('[data-testid=\"price-moves\"]')"))->toBeNull();

    $page->fill('#price-from', '2027-05');
    waitForPersonal($page, "document.querySelector('[data-testid=\"price-moves\"]')");
    personalShot($page, 'price-dialog', $width);

    expect(personalText($page, '[data-testid="price-moves"]'))->toContain('den första förfaller i maj 2027')
        ->and($page->script(PERSONAL_DIALOG_FITS))->toBeTrue();

    // Paid once there is nothing after it, in a month it is due anyway too.
    $page->click('#price-interval');
    $page->click('[role="option"]:has-text("En gång")');
    waitForPersonal($page, "document.querySelector('[data-testid=\"price-last\"]')");
    $page->fill('#price-from', '2027-03');
    waitForPersonal($page, "document.querySelector('[data-testid=\"price-last\"]').innerText.includes('mars 2027')");
    personalShot($page, 'price-dialog-last', $width);

    expect(personalText($page, '[data-testid="price-last"]'))->toBe('Det här blir den sista betalningen, i mars 2027.')
        ->and($page->script("document.querySelector('[data-testid=\"price-moves\"]')"))->toBeNull();
})->with([375, 1280]);

it('shows a price after the last month as never used, and removes it', function (int $width): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);
    $editor = resolve(PaymentEditor::class);
    $editor->setPrice($gym, new PaymentPrice(PersonalHome::month('2026-06'), Money::of(32000, 'SEK'), PaymentInterval::Month));
    $editor->setPrice($gym, new PaymentPrice(PersonalHome::month('2027-04'), Money::of(35000, 'SEK'), PaymentInterval::Month));
    $editor->change($gym, ['last_month' => PersonalHome::month('2027-02')]);

    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/payments'), $width);
    $page->click('[data-payment="Gym"] summary');
    personalShot($page, 'unused-price', $width);

    expect(personalText($page, '[data-testid="unused-price"]'))->toContain('350,00 kr från april 2027 används aldrig')
        ->and($page->script("document.querySelectorAll('[data-price]').length"))->toBe(2)
        ->and($page->script(PERSONAL_FITS))->toBeTrue();

    $page->click('[data-testid="unused-price"] button');
    waitForPersonal($page, "document.querySelector('[data-testid=\"confirm-delete\"]')");
    $page->click('[data-testid="confirm-delete"]');
    waitForPersonal($page, "!document.querySelector('[data-testid=\"unused-price\"]') && !document.querySelector('[role=\"dialog\"]')");
    waitForPersonalFocus($page, '[data-payment="Gym"] h3');
    expect($gym->prices()->count())->toBe(2);

    $page->click('[data-payment="Gym"] [data-testid="delete-payment"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"confirm-delete\"]')");
    $page->click('[data-testid="confirm-delete"]');
    waitForPersonal($page, "!document.querySelector('[data-payment=\"Gym\"]') && !document.querySelector('[role=\"dialog\"]')");
    waitForPersonalFocus($page, 'h1');
})->with([375, 1280]);

it('changes the amount of a one-off payment until its month is closed', function (int $width): void {
    $bike = PersonalHome::payment($this->sam, 'Cykel', 400000, '2026-12', PaymentInterval::Once);
    $month = personalMonth($this->sam);

    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/payments'), $width);
    $page->click('[data-payment="Cykel"] [data-testid="edit-payment"]');
    waitForPersonal($page, "document.querySelector('#payment-name')");
    expect(personalText($page, '[role="dialog"]'))->toContain('Beloppet ändras med knappen Ändra beloppet.')
        ->and($page->script("document.querySelector('#payment-last')"))->toBeNull();
    $page->keys('#payment-name', 'Escape');
    waitForPersonal($page, "!document.querySelector('[role=\"dialog\"]')");

    $page->click('[data-payment="Cykel"] [data-testid="new-price"]');
    waitForPersonal($page, "document.querySelector('#price-amount')");
    expect($page->script("document.querySelectorAll('#price-from, #price-interval').length"))->toBe(0);
    $page->fill('#price-amount', '3 500');
    personalShot($page, 'one-off-amount', $width);
    $page->click('[data-testid="save-price"]');
    waitForPersonal($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-payment=\"Cykel\"]').innerText.replace(/\\s/g, ' ').includes('3 500,00 kr')");
    expect($bike->prices()->sole()->amount->minor)->toBe(350000);

    // Closed somewhere else after the page was read: the reason is shown, though no field is wrong.
    resolve(PersonalMonthEditor::class)->close($month, confirmed: true);
    $page->click('[data-payment="Cykel"] [data-testid="new-price"]');
    waitForPersonal($page, "document.querySelector('#price-amount')");
    $page->fill('#price-amount', '3 000')->click('[data-testid="save-price"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"api-action-alert\"]')");

    expect(personalText($page, '[data-testid="api-action-alert"]'))->toBe('Betalningen finns i en stängd månad. Öppna månaden igen för att ändra beloppet.')
        ->and($bike->prices()->sole()->amount->minor)->toBe(350000);
})->with([375, 1280]);

it('shows on a phone why a payment was not saved', function (): void {
    PersonalHome::payment($this->sam, 'Gym', 30000, '2026-03');

    personalSignIn($this, $this->sam);
    $page = visit('/personal/payments')->resize(375, 480)->assertNoSmoke();
    $page->script(pageRenderedScript());

    // A final month before the first, for one there is and for a new one.
    $page->click('[data-payment="Gym"] [data-testid="edit-payment"]');
    waitForPersonal($page, "document.querySelector('#payment-last')");
    $page->fill('#payment-last', '2026-02')->click('[data-testid="save-payment"]');
    waitForPersonal($page, "[...document.querySelectorAll('[data-slot=\"input-error\"]')].some((error) => error.innerText.includes('mars 2026'))");
    $page->script(waitUntilScript('document.getAnimations().every((animation) => animation.playState !== "running")'));
    expect(personalIsSeen($page, '[role="dialog"] [data-slot="input-error"]'))->toBeTrue();

    // Deleted somewhere else: the API's reason is about no field, and stands at the top of a form longer than the screen.
    $this->sam->personalPayments()->sole()->delete();
    $page->fill('#payment-last', '2027-02')->click('[data-testid="save-payment"]');
    waitForPersonal($page, "document.querySelector('[role=\"dialog\"] [data-testid=\"api-action-alert\"]')");
    expect(personalIsSeen($page, '[role="dialog"] [data-testid="api-action-alert"]'))->toBeTrue();
    $page->keys('#payment-name', 'Escape');
    waitForPersonal($page, "!document.querySelector('[role=\"dialog\"]')");

    $page->click('[data-testid="add-payment"]');
    waitForPersonal($page, "document.querySelector('#payment-first')");
    $page->type('#payment-name', 'Tidning')->type('#payment-amount', '99')->fill('#payment-last', '2026-11')->click('[data-testid="save-payment"]');
    waitForPersonal($page, "[...document.querySelectorAll('[data-slot=\"input-error\"]')].some((error) => error.innerText.includes('december 2026'))");
    expect(personalIsSeen($page, '[role="dialog"] [data-slot="input-error"]'))->toBeTrue()
        ->and($this->sam->personalPayments()->count())->toBe(0);
});

it('sends whether others see a payment only when it was changed', function (): void {
    $gym = PersonalHome::payment($this->sam, 'Gym', 30000);

    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/payments'));
    // Shown to others somewhere else after the page was read.
    resolve(PaymentEditor::class)->change($gym, ['shared' => true]);
    $page->click('[data-payment="Gym"] [data-testid="edit-payment"]');
    waitForPersonal($page, "document.querySelector('#payment-comment')");
    $page->type('#payment-comment', 'Säg upp i vår')->click('[data-testid="save-payment"]');
    waitForPersonal($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-payment=\"Gym\"]').innerText.includes('Säg upp')");

    expect($gym->refresh()->shared)->toBeTrue()->and($gym->comment)->toBe('Säg upp i vår');

    $page->click('[data-payment="Gym"] [data-testid="edit-payment"]');
    waitForPersonal($page, "document.querySelector('#payment-shared')");
    $page->click('#payment-shared')->click('[data-testid="save-payment"]');
    waitForPersonal($page, "!document.querySelector('[role=\"dialog\"]')");

    expect($gym->refresh()->shared)->toBeFalse()->and($gym->comment)->toBe('Säg upp i vår');
});

it('sets the pay from a month on', function (int $width): void {
    personalSignIn($this, $this->sam);
    $page = personalPage(visit('/personal/payments'), $width);
    expect(personalText($page, '[data-testid="pay"]'))->toContain('används din inkomst i hushållets inställningar');

    $page->click('[data-testid="set-pay"]');
    waitForPersonal($page, "document.querySelector('#pay-amount')");
    $page->type('#pay-amount', '30 000');
    personalShot($page, 'pay-dialog', $width);
    $page->click('[data-testid="save-pay"]');
    waitForPersonal($page, "document.querySelector('[data-pay=\"2026-12\"]')");
    personalShot($page, 'pay', $width);

    expect(personalText($page, '[data-pay="2026-12"]'))->toBe('30 000,00 kr · gäller från december 2026 · används nu');

    // There is none before it, so the income of the household is next.
    $page->click('[data-pay="2026-12"] button');
    waitForPersonal($page, "document.querySelector('[data-testid=\"confirm-delete\"]')");
    personalShot($page, 'remove-only-pay', $width);
    expect(personalText($page, '[role="dialog"]'))->toContain('Det finns ingen lön före den.', 'används din inkomst i hushållets inställningar');
    $page->click('[data-testid="confirm-delete"]');
    waitForPersonal($page, "!document.querySelector('[data-pay]') && !document.querySelector('[role=\"dialog\"]')");
    waitForPersonalFocus($page, '#personal-pay');
})->with([375, 1280]);

it('says what the whole page includes before it is shared', function (int $width, string $locale): void {
    personalMonth($this->sam);

    personalSignIn($this, $this->sam, $locale);
    $page = personalPage(visit('/personal/payments'), $width);
    $page->click('[data-share="Kim"] [role="combobox"]');
    $page->click('[role="option"]:has-text("'.($locale === 'sv' ? 'Hela sidan' : 'The whole page').'")');
    waitForPersonal($page, "document.querySelector('[data-testid=\"whole-page\"]')");
    personalShot($page, 'share-whole-page', $width, $locale);

    expect(personalText($page, '[data-testid="whole-page"]'))->toContain($locale === 'sv' ? 'Din egen del av hushållets kostnader' : "Your own part of the household's costs")
        ->and(personalText($page, '[data-testid="whole-page"]'))->toContain($locale === 'sv' ? 'Varje utgift du skriver upp, din del av Skuldboken och vart dina pengar tar vägen' : 'Every expense you enter, your share of the ledger, and where your money goes')
        ->toContain($locale === 'sv' ? 'Vilket kort du betalade med.' : 'Which card you paid with.')
        ->and($page->script(PERSONAL_DIALOG_FITS))->toBeTrue()
        ->and(PersonalShares::anyWith($this->kim))->toBeFalse();

    $page->click('[data-testid="confirm-share"]');
    waitForPersonal($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-share=\"Kim\"]').innerText.includes('".($locale === 'sv' ? 'Hela sidan' : 'The whole page')."')");
    $page->click('[data-share="Robin"] [role="combobox"]');
    $page->click('[role="option"]:has-text("'.($locale === 'sv' ? 'Valda betalningar' : 'Picked payments').'")');
    waitForPersonal($page, "document.querySelector('[data-share=\"Robin\"]').innerText.includes('".($locale === 'sv' ? 'Ingen betalning visas' : 'No payment is shown')."')");
    personalShot($page, 'sharing', $width, $locale);

    expect(PersonalShares::of($this->sam))->toBe([$this->kim->id => ShareLevel::All, $this->robin->id => ShareLevel::Picked])
        ->and(PersonalShare::query()->where('recipient_id', $this->kim->id)->sole()->includes_expenses)->toBeTrue()
        ->and($page->script(PERSONAL_FITS))->toBeTrue();
})->with('screens');

it('shows the whole page of someone with nothing to change', function (int $width, string $locale): void {
    personalMonth($this->sam);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All, true);

    personalSignIn($this, $this->kim, $locale);
    $page = personalPage(visit('/personal/shared'), $width);
    personalShot($page, 'shared', $width, $locale);
    $page->click('[data-person="Sam"] a[href$="/months"]');
    waitForPersonal($page, "document.querySelector('[data-testid=\"month-figures\"]')");
    personalShot($page, 'shared-month', $width, $locale);

    expect(personalText($page, '[data-testid="left"]'))->toBe($locale === 'sv' ? '18 442,70 kr' : 'SEK 18,442.70')
        ->and($page->script("document.querySelector('h1').innerText"))->toBe('Sam')
        ->and($page->script(PERSONAL_BUTTONS))->toBe(0)
        ->and($page->script(PERSONAL_FITS))->toBeTrue();

    $page->click('main nav a[href$="/payments"]');
    waitForPersonal($page, "document.querySelector('[data-payment=\"Mobil\"]')");
    personalShot($page, 'shared-whole-payments', $width, $locale);

    expect($page->script(PERSONAL_BUTTONS))->toBe(0)
        ->and($page->script(PERSONAL_FITS))->toBeTrue();
})->with('screens');

it('shows picked payments and no hint of others', function (int $width, string $locale): void {
    personalMonth($this->sam);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::Picked);
    $path = '/personal/shared/'.$this->sam->id.'/payments';

    personalSignIn($this, $this->kim, $locale);
    $page = personalPage(visit($path), $width);
    personalShot($page, 'shared-picked-none', $width, $locale);
    expect(personalText($page, '[data-testid="no-payments"]'))->toBe($locale === 'sv' ? 'Det finns inga betalningar än.' : 'There are no payments yet.');

    resolve(PaymentEditor::class)->change($this->sam->personalPayments()->where('name', 'Mobil')->sole(), ['shared' => true]);
    personalSignIn($this, $this->kim, $locale);
    $page = personalPage(visit($path), $width);
    personalShot($page, 'shared-picked', $width, $locale);

    expect(personalText($page, '[data-testid="sum"]'))->toBe($locale === 'sv' ? 'Att betala i december 299,00 kr' : 'Due in December SEK 299.00')
        ->and($page->script("document.querySelectorAll('[data-payment]').length"))->toBe(1)
        // Neither that they are picked nor how many there are.
        ->and(mb_strtolower(personalText($page)))->not->toContain('vald')->not->toContain('picked')->not->toContain('gym')->not->toContain('delar')
        ->and($page->script(PERSONAL_BUTTONS))->toBe(0)
        ->and($page->script(PERSONAL_FITS))->toBeTrue();
})->with('screens');
