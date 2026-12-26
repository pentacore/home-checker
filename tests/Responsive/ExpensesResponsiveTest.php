<?php

declare(strict_types=1);

use App\Categories\Category;
use App\Categories\DefaultCategories;
use App\Ledger\EntryKind;
use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\PersonalMonth;
use App\Personal\PersonalShare;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Tests\Support\PersonalHome;
use Tests\Support\SpendingHome;

/*
 * The page for expenses, its form and what they change in the month, on a phone and on a wide screen, in both languages: what
 * they say, that they fit, that nothing is saved twice, and that a page of someone else has nothing to change.
 */

const EXPENSES_FITS = 'document.documentElement.scrollWidth <= window.innerWidth';

/** All that could change something on the page, besides what only chooses what is shown. */
const EXPENSES_CHANGES = "[...document.querySelectorAll('main button:not([data-sidebar], [data-bar], [data-testid=\"choose-none\"], [data-testid=\"show-all-entries\"], [data-testid=\"sorting\"] *), main input, main form')].length";

const EXPENSES_DIALOG_FITS = <<<'JS'
    (() => {
        const dialog = document.querySelector('[role="dialog"]');
        const box = dialog.getBoundingClientRect();

        return box.left >= 0 && box.right <= window.innerWidth && dialog.scrollWidth <= dialog.clientWidth;
    })()
    JS;

dataset('sizes and languages', [
    'phone, Swedish' => [375, 'sv'],
    'phone, English' => [375, 'en'],
    'desktop, Swedish' => [1280, 'sv'],
    'desktop, English' => [1280, 'en'],
]);

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 404)]);

    $this->home = SpendingHome::make();
    $this->sam = $this->home->sam;
    $this->alex = $this->home->alex;
    $this->kim = User::factory()->inHousehold($this->home->household)->contributor()->create(['name' => 'Kim']);
    $this->kim->contributions()->delete();

    $this->categories = [];

    foreach (['Boende', 'Mat', 'Transport', 'Hälsa', 'Kläder', 'Nöjen', 'Abonnemang', 'Skulder', 'Övrigt'] as $order => $name) {
        $this->categories[$name] = Category::factory()->for($this->home->household)->create(['name' => $name, 'sort_order' => $order])->id;
    }
});

/** The example of the design: December with the household, a loan, a subscription, food, a cinema and a dinner. */
function expensesExample(mixed $test): void
{
    $test->home->withExample();
    $test->home->household->costItems()->update(['category_id' => $test->categories['Boende']]);
    $test->sam->personalPayments()->update(['category_id' => $test->categories['Abonnemang']]);
    $test->sam->personalDebts()->update(['category_id' => $test->categories['Skulder']]);
    PersonalExpense::query()->where('description', 'Veckohandling')->update(['category_id' => $test->categories['Mat']]);
    PersonalExpense::query()->where('description', 'Bio')->update(['category_id' => $test->categories['Nöjen']]);
    $test->home->entry($test->sam, categoryId: $test->categories['Mat']);
    $test->home->open();
}

function expensesSignIn(mixed $test, User $user, string $locale = 'sv'): void
{
    User::query()->update(['locale' => $locale]);
    $test->actingAs($user->refresh())->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()]);
}

function expensesPage(mixed $visit, int $width = 375): mixed
{
    $page = $visit->resize($width, 812)->assertNoSmoke();
    $page->script(pageRenderedScript());

    return $page;
}

function expensesWait(mixed $page, string $condition): void
{
    $page->script(waitUntilScript($condition));
}

/** The text of an element with ordinary spaces. */
function expensesText(mixed $page, string $selector = 'main'): string
{
    return (string) $page->script('document.querySelector('.json_encode($selector, JSON_THROW_ON_ERROR).').innerText.replace(/\s+/g, " ").trim()');
}

function expensesShot(mixed $page, string $name): void
{
    $page->script(waitUntilScript('document.getAnimations().every((animation) => animation.playState !== "running")'));
    $page->screenshot(! $page->script("document.querySelector('[role=\"dialog\"]') !== null"), "expenses-{$name}");
}

function expensesOpenForm(mixed $page): void
{
    $page->click('[data-testid="add-expense"]');
    expensesWait($page, "document.querySelector('#expense-amount')");
}

/** Makes the browser lose the requests that save which card an entry was paid with. */
function expensesLoseCards(mixed $page): void
{
    $page->script(<<<'JS'
        (() => {
            const open = XMLHttpRequest.prototype.open;
            window.loseCards = true;
            XMLHttpRequest.prototype.open = function (method, url, ...rest) {
                const lost = window.loseCards && /ledger-entries\/\d+\/card/.test(String(url));

                return open.call(this, method, lost ? '/api/v1/nowhere' : url, ...rest);
            };
        })()
        JS);
}

it('shows where the money went, and one category when it is chosen', function (int $width, string $locale): void {
    expensesExample($this);
    $sv = $locale === 'sv';

    expensesSignIn($this, $this->sam, $locale);
    $page = expensesPage(visit('/personal/expenses'), $width);
    expensesShot($page, "page-{$width}-{$locale}");

    expect(expensesText($page, '[data-testid="total-amount"]'))->toBe($sv ? '11 990,00 kr' : 'SEK 11,990.00')
        ->and(expensesText($page, '[data-testid="total"]'))->toContain($sv ? 'Totalt i december hittills' : 'Total in December so far')
        ->and($page->script("[...document.querySelectorAll('[data-bar]')].map((bar) => bar.innerText.split('\\n')[0])"))
        ->toBe(['Boende', 'Mat', 'Skulder', 'Nöjen', 'Abonnemang'])
        ->and($page->script(EXPENSES_FITS))->toBeTrue();

    // With the keyboard, there and back.
    $mat = '[data-bar="'.$this->categories['Mat'].'"]';
    $page->keys($mat, 'Enter');
    expensesWait($page, "location.search === '?category={$this->categories['Mat']}'");
    // The bars grow into place.
    $page->wait(1);
    expensesShot($page, "chosen-{$width}-{$locale}");

    expect($page->script("document.querySelector('{$mat}').getAttribute('aria-pressed')"))->toBe('true')
        ->and($page->script("document.activeElement === document.querySelector('{$mat}')"))->toBeTrue()
        ->and(expensesText($page, '[data-testid="list-title"]'))->toBe($sv ? 'Mat i december: 3 500,00 kr' : 'Mat in December: SEK 3,500.00')
        ->and($page->script("document.querySelector('[data-testid=\"list-title\"]').getAttribute('role')"))->toBe('status')
        ->and($page->script("[...document.querySelectorAll('[data-entry]')].map((entry) => entry.dataset.entry)"))->toEqualCanonicalizing(['Veckohandling', 'Middag'])
        ->and(expensesText($page, '[data-entry="Middag"]'))->toContain($sv ? 'din del, Skuldboken' : 'your share, the ledger')->toContain('300')
        ->and($page->script(EXPENSES_FITS))->toBeTrue();

    $page->keys($mat, 'Enter');
    expensesWait($page, "location.search === '' && document.querySelectorAll('[data-entry]').length === 6");
    $page->assertNoSmoke();
})->with('sizes and languages');

it('keeps the chosen category in the address, in another month too', function (): void {
    expensesExample($this);

    expensesSignIn($this, $this->sam);
    $page = expensesPage(visit('/personal/expenses?category='.$this->categories['Nöjen']));
    expect(expensesText($page, '[data-testid="list-title"]'))->toStartWith('Nöjen i december');

    $page->click('[data-testid="previous-month"]');
    expensesWait($page, "location.pathname.endsWith('/2026-11')");
    expensesWait($page, "document.querySelector('[data-testid=\"month-name\"]').innerText.includes('november')");

    // Nothing went to it, which is said rather than that the choice goes away.
    expect($page->script('location.search'))->toBe('?category='.$this->categories['Nöjen'])
        ->and(expensesText($page, '[data-testid="list-title"]'))->toBe('Nöjen i november: 0,00 kr');
});

it('adds up from what left the money to the total, to the last öre', function (int $width): void {
    expensesExample($this);
    $this->home->entry($this->alex, 33333, '2026-12-14');
    $this->home->entry($this->sam, 12345, '2026-12-15', EntryKind::Debt);

    expensesSignIn($this, $this->sam);
    $page = expensesPage(visit('/personal/expenses'), $width);
    $page->click('[data-testid="explanation"] summary');
    expensesShot($page, "explanation-{$width}");

    /** @var array<string, string> $terms */
    $terms = $page->script("Object.fromEntries([...document.querySelectorAll('[data-term]')].map((cell) => [cell.dataset.term, cell.innerText]))");
    $minor = array_map(fn (string $text): int => (int) preg_replace('/\D/', '', $text) * (preg_match('/[-−]/u', $text) === 1 ? -1 : 1), $terms);
    $total = $minor['total'];
    unset($minor['total']);

    expect(array_sum($minor))->toBe($total)
        ->and(array_keys($minor))->toBe(['out', 'laid_out', 'lent_and_repaid', 'share_of_others'])
        ->and($page->script(EXPENSES_FITS))->toBeTrue();
})->with([375, 1280]);

it('takes fifteen categories and three hundred expenses', function (int $width, string $scheme): void {
    foreach (['Resor', 'Djur', 'Husgeråd och trädgårdsredskap', 'Presenter', 'Hobby', 'Barn'] as $order => $name) {
        $this->categories[$name] = Category::factory()->for($this->home->household)->create(['name' => $name, 'sort_order' => 20 + $order])->id;
    }

    $ids = array_values($this->categories);

    foreach (range(0, 299) as $index) {
        $this->home->expense(1000 + 137 * $index, sprintf('2026-%02d-%02d', 12 - $index % 3, 1 + $index % 17), 'Inköp '.$index)
            // Every sixteenth has none.
            ->update(['category_id' => $ids[$index % 16] ?? null]);
    }

    expensesSignIn($this, $this->sam);
    $visit = visit('/personal/expenses?category='.$this->categories['Mat']);
    $page = expensesPage($scheme === 'dark' ? $visit->inDarkMode() : $visit, $width);
    expensesShot($page, "many-{$width}-{$scheme}");

    $bars = $page->script("[...document.querySelectorAll('[data-bar]')].map((bar) => bar.dataset.bar)");
    expect($bars)->toHaveCount(16)
        ->and(end($bars))->toBe('uncategorised')
        ->and($page->script(EXPENSES_FITS))->toBeTrue();

    $page->click('[data-testid="choose-none"]');
    expensesWait($page, "document.querySelectorAll('[data-entry]').length === 40");
    $page->click('[data-testid="show-all-entries"]');
    expensesWait($page, "document.querySelectorAll('[data-entry]').length === 100");
    expect($page->script(EXPENSES_FITS))->toBeTrue();
})->with([[375, 'light'], [375, 'dark'], [1280, 'light'], [1280, 'dark']]);

it('says what is missing instead of a total', function (int $width, string $locale): void {
    expensesExample($this);
    PersonalHome::cost($this->home->household, 10000, 'EUR');

    expensesSignIn($this, $this->sam, $locale);
    $page = expensesPage(visit('/personal/expenses'), $width);
    expensesShot($page, "missing-{$width}-{$locale}");

    expect(expensesText($page, '[data-testid="total-amount"]'))->toBe('–')
        ->and($page->script("document.querySelectorAll('[data-testid=\"missing\"]').length"))->toBeGreaterThan(0)
        ->and($page->script("document.querySelectorAll('[data-testid=\"difference\"], [data-testid=\"explanation\"]').length"))->toBe(0)
        // What is known is still there.
        ->and($page->script("document.querySelectorAll('[data-bar=\"{$this->categories['Mat']}\"]').length"))->toBe(1)
        ->and($page->script("document.querySelectorAll('[data-testid=\"without-total\"]').length"))->toBe(1)
        ->and($page->script(EXPENSES_FITS))->toBeTrue();
})->with('sizes and languages');

it('is of use before any month is started, and when nothing is entered', function (int $width, string $locale): void {
    expensesSignIn($this, $this->kim, $locale);
    $page = expensesPage(visit('/personal/expenses'), $width);
    expensesShot($page, "empty-{$width}-{$locale}");

    expect(expensesText($page, '[data-testid="start"]'))->toContain($locale === 'sv' ? 'Kom igång' : 'Get started')
        ->and(expensesText($page, '[data-testid="split"]'))->toContain($locale === 'sv' ? 'Inget är uppskrivet i december.' : 'Nothing is entered in December.')
        ->and($page->script(EXPENSES_FITS))->toBeTrue();

    expensesOpenForm($page);

    // A contributor does not write in the ledger.
    expect($page->script("document.querySelectorAll('[data-testid=\"is-shared\"]').length"))->toBe(0);

    $page->type('#expense-amount', '49,50')->type('#expense-what', 'Kaffe');
    $page->keys('#expense-what', 'Enter');
    expensesWait($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-entry=\"Kaffe\"]')");

    expect(PersonalMonth::query()->count())->toBe(0)
        ->and(PersonalExpense::query()->sole()->base_minor)->toBe(4950)
        ->and(expensesText($page, '[data-testid="saved"]'))->toContain('Kaffe');
    $page->assertNoSmoke();
})->with('sizes and languages');

it('saves one after another, and never one twice', function (int $width): void {
    expensesExample($this);

    expensesSignIn($this, $this->sam);
    $page = expensesPage(visit('/personal/expenses'), $width);
    expensesOpenForm($page);
    expensesShot($page, "form-own-{$width}");

    expect($page->script("document.querySelector('[data-testid=\"is-own\"]').checked"))->toBeTrue()
        ->and($page->script("document.querySelector('#expense-day').value"))->toBe('2026-12-17')
        ->and($page->script(EXPENSES_DIALOG_FITS))->toBeTrue();

    // The category last used for the same text comes by itself.
    $page->type('#expense-amount', '412,50')->type('#expense-what', 'veckohandling');
    expensesWait($page, "document.querySelector('#expense-category').innerText.includes('Mat')");
    $page->script("(() => { const button = document.querySelector('[data-testid=\"save-and-more\"]'); button.click(); button.click(); document.querySelector('[data-testid=\"expense-form\"]').requestSubmit(); })()");
    expensesWait($page, "document.querySelector('[data-testid=\"saved-one\"]').innerText !== ''");
    expensesWait($page, "document.activeElement.id === 'expense-amount'");

    expect(PersonalExpense::query()->where('description', 'veckohandling')->count())->toBe(1)
        ->and($page->script("document.querySelector('#expense-amount').value + document.querySelector('#expense-what').value"))->toBe('')
        ->and(expensesText($page, '#expense-category'))->toBe('Mat');

    $page->type('#expense-amount', '20')->type('#expense-what', 'Bröd');
    $page->script("(() => { const form = document.querySelector('[data-testid=\"expense-form\"]'); form.requestSubmit(); form.requestSubmit(); })()");
    expensesWait($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-entry=\"Bröd\"]')");

    expect(PersonalExpense::query()->where('description', 'Bröd')->sole()->category_id)->toBe($this->categories['Mat']);
    $page->assertNoSmoke();
})->with([375, 1280]);

it('says at the field what is wrong, from the page and from the server', function (int $width): void {
    expensesSignIn($this, $this->sam);
    $page = expensesPage(visit('/personal/expenses'), $width);
    expensesOpenForm($page);
    $page->click('[data-testid="save-expense"]');
    expensesWait($page, "document.activeElement.id === 'expense-amount'");
    expect(expensesText($page, '[role="dialog"]'))->toContain('Ange ett belopp')->toContain('Ange vad det gällde.');

    // Further ahead than the server takes.
    $page->type('#expense-amount', '100')->type('#expense-what', 'Resa');
    $page->script("(() => { const day = document.querySelector('#expense-day'); day.value = '2028-06-01'; day.dispatchEvent(new Event('input', { bubbles: true })); })()");
    $page->click('[data-testid="save-expense"]');
    expensesWait($page, "document.activeElement.id === 'expense-day'");
    expensesShot($page, "form-errors-{$width}");

    expect(PersonalExpense::query()->count())->toBe(0)
        ->and($page->script("document.querySelector('#expense-day').closest('.grid').querySelector('p.text-red-600, [class*=\"red\"], [class*=\"destructive\"]') !== null"))->toBeTrue();
})->with([375, 1280]);

it('shares an expense with a card, says who sees it, and that it is to come', function (int $width, string $locale): void {
    $this->home->card();
    $sv = $locale === 'sv';

    expensesSignIn($this, $this->sam, $locale);
    $page = expensesPage(visit('/personal/expenses'), $width);
    expensesOpenForm($page);
    $page->type('#expense-amount', '600')->type('#expense-what', 'Middag');
    $page->click('[data-testid="is-shared"]');
    $page->click('#expense-card');
    $page->click('[role="option"]:has-text("Kortet")');
    $page->script("(() => { const day = document.querySelector('#expense-day'); day.value = '2026-12-24'; day.dispatchEvent(new Event('input', { bubbles: true })); })()");
    expensesWait($page, "document.querySelector('[data-testid=\"ahead\"]')");
    expensesShot($page, "form-shared-{$width}-{$locale}");

    expect(expensesText($page, '[data-testid="seen-by"]'))->toContain('Alex')
        ->and(expensesText($page, '[data-testid="ahead"]'))->toContain($sv ? 'räknas den direkt' : 'counts at once')
        ->and($page->script(EXPENSES_DIALOG_FITS))->toBeTrue();

    $page->script("(() => { const button = document.querySelector('[data-testid=\"save-expense\"]'); button.click(); button.click(); })()");
    expensesWait($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-entry=\"Middag\"]')");

    expect(LedgerEntry::query()->sole()->description)->toBe('Middag')
        ->and(expensesText($page, '[data-entry="Middag"]'))->toContain($sv ? 'betald med Kortet' : 'paid with Kortet')->toContain($sv ? 'kommande' : 'upcoming');
})->with('sizes and languages');

it('never enters a shared expense twice when its card was not saved', function (int $width): void {
    $this->home->card();

    expensesSignIn($this, $this->sam);
    $page = expensesPage(visit('/personal/expenses'), $width);
    expensesLoseCards($page);
    expensesOpenForm($page);
    $page->type('#expense-amount', '600')->type('#expense-what', 'Middag');
    $page->click('[data-testid="is-shared"]');
    $page->click('#expense-card');
    $page->click('[role="option"]:has-text("Kortet")');
    $page->click('[data-testid="save-and-more"]');
    expensesWait($page, "document.querySelector('[data-testid=\"card-pending\"]')");
    expensesWait($page, "document.activeElement.dataset.testid === 'retry-card'");
    expensesShot($page, "card-pending-{$width}");

    // There is no form to send again, only the card.
    expect($page->script("document.querySelectorAll('[data-testid=\"expense-form\"]').length"))->toBe(0)
        ->and(LedgerEntry::query()->count())->toBe(1);

    $page->click('[data-testid="retry-card"]');
    expensesWait($page, "!document.querySelector('[data-testid=\"retry-card\"]').disabled");
    $page->script('window.loseCards = false');
    $page->click('[data-testid="retry-card"]');
    expensesWait($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-entry=\"Middag\"]')?.innerText.includes('Kortet')");

    expect(LedgerEntry::query()->count())->toBe(1);
})->with([375, 1280]);

it('changes, shares and removes an expense', function (int $width): void {
    $this->home->expense(20000, '2026-12-05', 'Bio');
    $this->home->expense(10000, '2026-12-06', 'Taxi');

    expensesSignIn($this, $this->sam);
    $page = expensesPage(visit('/personal/expenses'), $width);
    $page->click('[data-entry="Bio"] [data-testid="edit-expense"]');
    expensesWait($page, "document.querySelector('#expense-amount')?.value === '200.00'");
    $page->click('#expense-category');
    $page->click('[role="option"]:has-text("Nöjen")');
    $page->click('[data-testid="is-shared"]');
    expensesShot($page, "form-becomes-shared-{$width}");
    expect(expensesText($page, '[data-testid="no-way-back"]'))->toContain('kan inte bli bara din igen');
    $page->click('[data-testid="save-expense"]');
    expensesWait($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-entry=\"Bio\"]').innerText.includes('Skuldboken')");

    expect(LedgerEntry::query()->sole()->category_id)->toBe($this->categories['Nöjen'])
        ->and(PersonalExpense::query()->sole()->description)->toBe('Taxi');

    $page->click('[data-entry="Taxi"] [data-testid="edit-expense"]');
    expensesWait($page, "document.querySelector('[data-testid=\"remove-expense\"]')");
    $page->click('[data-testid="remove-expense"]');
    expensesWait($page, "document.querySelector('[data-testid=\"confirm-delete\"]')");
    $page->click('[data-testid="confirm-delete"]');
    expensesWait($page, "!document.querySelector('[data-entry=\"Taxi\"]') && !document.querySelector('[role=\"dialog\"]')");
    expensesWait($page, "document.activeElement.tagName === 'H1'");

    expect(PersonalExpense::query()->count())->toBe(0);
})->with([375, 1280]);

it('lets only the category be changed in a closed month', function (): void {
    expensesExample($this);
    $this->home->close();

    expensesSignIn($this, $this->sam);
    $page = expensesPage(visit('/personal/expenses'));
    $page->click('[data-entry="Bio"] [data-testid="edit-expense"]');
    expensesWait($page, "document.querySelector('#expense-category')");
    expect($page->script("document.querySelectorAll('#expense-amount, #expense-day, [data-testid=\"remove-expense\"]').length"))->toBe(0);

    $page->click('#expense-category');
    $page->click('[role="option"]:has-text("Övrigt")');
    $page->click('[data-testid="save-expense"]');
    expensesWait($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-entry=\"Bio\"]').innerText.includes('Övrigt')");

    expect(PersonalExpense::query()->where('description', 'Bio')->sole()->category_id)->toBe($this->categories['Övrigt']);
});

it('asks whether two are the same purchase, and takes away the own one alone', function (int $width): void {
    $this->home->expense(60000, '2026-12-11', 'Middag ute');
    $this->home->entry($this->sam);
    $this->home->expense(40000, '2026-12-02', 'Biljetter');
    $this->home->entry($this->sam, 40000, '2026-12-02');

    expensesSignIn($this, $this->sam);
    $page = expensesPage(visit('/personal/expenses'), $width);
    expensesShot($page, "same-{$width}");
    $first = expensesText($page, '[data-testid="same-purchase"]');
    expect($first)->toContain('Är det samma köp?');

    $page->click('[data-testid="keep-both"]');
    expensesWait($page, "document.querySelector('[data-testid=\"same-purchase\"]').innerText.replace(/\\s+/g, ' ').trim() !== ".json_encode($first, JSON_THROW_ON_ERROR));
    $page->click('[data-testid="remove-mine"]');
    expensesWait($page, "!document.querySelector('[data-testid=\"same-purchase\"]')");

    expect(PersonalExpense::query()->sole()->description)->toBe(str_contains($first, 'Middag ute') ? 'Middag ute' : 'Biljetter')
        ->and(LedgerEntry::query()->count())->toBe(2);
})->with([375, 1280]);

it('asks about each one who sees the page, and tells only that one', function (int $width, string $locale): void {
    expensesExample($this);

    foreach ([$this->alex, $this->kim] as $reader) {
        PersonalShares::set($this->sam, $reader, ShareLevel::All);
    }

    PersonalShare::query()->update(['includes_expenses' => null]);

    expensesSignIn($this, $this->sam, $locale);
    $page = expensesPage(visit('/personal/expenses'), $width);
    expensesShot($page, "ask-{$width}-{$locale}");
    expect(expensesText($page, '[data-ask="Kim"]'))->toContain($locale === 'sv' ? 'Ska Kim se dina utgifter också?' : 'Should Kim see your expenses too?');

    $page->click('[data-ask="Kim"] [data-testid="answer-yes"]');
    expensesWait($page, "!document.querySelector('[data-ask=\"Kim\"]')");
    expect(PersonalShare::query()->pluck('includes_expenses', 'recipient_id')->all())->toBe([$this->alex->id => null, $this->kim->id => true]);

    // Where the sharing is, the other one is asked about too, and an answer can be changed.
    $page = expensesPage(visit('/personal/payments'), $width);
    expensesShot($page, "ask-sharing-{$width}-{$locale}");
    $page->click('[data-ask="Alex"] [data-testid="answer-no"]');
    expensesWait($page, "document.querySelector('#share-expenses-{$this->alex->id}')");
    $page->click('#share-expenses-'.$this->kim->id);
    expensesWait($page, "document.querySelector('#share-expenses-{$this->kim->id}').getAttribute('aria-checked') === 'false'");

    expect(PersonalShare::query()->pluck('includes_expenses', 'recipient_id')->all())->toBe([$this->alex->id => false, $this->kim->id => false])
        ->and($page->script(EXPENSES_FITS))->toBeTrue();
})->with('sizes and languages');

it('does not turn on a sharing that was ended elsewhere', function (): void {
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All);
    PersonalShare::query()->update(['includes_expenses' => null]);

    expensesSignIn($this, $this->sam);
    $page = expensesPage(visit('/personal/expenses'));
    PersonalShares::set($this->sam, $this->kim, null);
    $page->click('[data-ask="Kim"] [data-testid="answer-yes"]');
    expensesWait($page, "!document.querySelector('[data-ask=\"Kim\"]')");

    expect(PersonalShare::query()->count())->toBe(0);
});

it('has the expenses, the ledger and the way to more in the month', function (int $width, string $locale): void {
    expensesExample($this);
    $this->home->expense(120000, '2026-12-28', 'Julklappar');
    $this->home->expense(500000, '2026-12-29', 'Resa', card: $this->home->card());
    $this->home->expense(70000, '2027-02-10', 'Tågresa', card: $this->sam->personalDebts()->where('name', 'Kortet')->sole());
    $this->home->expense(30000, '2027-02-11', 'Konsert');
    $this->home->entry($this->sam, 20000, '2026-12-14', EntryKind::Debt);

    $sv = $locale === 'sv';

    expensesSignIn($this, $this->sam, $locale);
    $page = expensesPage(visit('/personal/months'), $width);
    expensesShot($page, "month-{$width}-{$locale}");
    $text = expensesText($page);

    expect($text)->toContain($sv ? 'varav 1 200,00 kr kommande' : 'of which SEK 1,200.00 upcoming')
        ->toContain($sv ? '5 000,00 kr på kort räknas inte i Kvar' : 'SEK 5,000.00 by card is not counted in Left')
        ->and(expensesText($page, '[data-testid="before-or-after"]'))->toBe($sv ? 'Efter de utgifter som är uppskrivna' : 'After the expenses that are entered')
        ->and(expensesText($page, '[data-others="2027-02"]'))->toContain($sv ? 'Utgifter 300,00 kr' : 'Expenses SEK 300.00')
        ->toContain($sv ? 'Köpt med kort 700,00 kr räknas inte i Kvar' : 'Bought by card SEK 700.00 not counted in Left')
        ->and($page->script(EXPENSES_FITS))->toBeTrue();

    $page->click('[data-testid="close-month"]');
    expensesWait($page, "document.querySelector('[data-testid=\"confirm-close\"]')");
    expensesShot($page, "month-close-{$width}-{$locale}");
    expect(expensesText($page, '[role="dialog"]'))->toContain($sv ? 'En kommande utgift räknas som betald: 1 200,00 kr' : 'An upcoming expense counts as paid: SEK 1,200.00');
    $page->click('[data-testid="confirm-close"]');
    expensesWait($page, "document.querySelector('[data-testid=\"reopen-month\"]') && !document.querySelector('[role=\"dialog\"]')");

    // The ledger goes on, and the closed month says what it would do.
    $this->home->entry($this->alex, 10000, '2026-12-15', EntryKind::Payment);
    $page = expensesPage(visit('/personal/months'), $width);
    expensesShot($page, "month-changed-{$width}-{$locale}");
    expect(expensesText($page, '[data-testid="ledger-changed"]'))->toContain($sv ? 'Skuldboken har ändrats sedan månaden stängdes' : 'The ledger has changed since the month was closed')
        ->toContain('100');
    $page->click('[data-testid="reopen-for-ledger"]');
    expensesWait($page, "document.querySelector('[data-testid=\"close-month\"]') && !document.querySelector('[data-testid=\"ledger-changed\"]')");
})->with('sizes and languages');

it('adds an expense from the month, and says where one of another month went', function (int $width): void {
    $this->home->open();

    expensesSignIn($this, $this->sam);
    $page = expensesPage(visit('/personal/months'), $width);
    expect(expensesText($page, '[data-testid="before-or-after"]'))->toBe('Före mat och andra vardagsutgifter');

    expensesOpenForm($page);
    $page->type('#expense-amount', '99')->type('#expense-what', 'Bok');
    $page->script("(() => { const day = document.querySelector('#expense-day'); day.value = '2027-01-05'; day.dispatchEvent(new Event('input', { bubbles: true })); })()");
    $page->click('[data-testid="save-expense"]');
    expensesWait($page, "document.querySelector('[data-testid=\"saved\"] a')");
    expect(expensesText($page, '[data-testid="saved"]'))->toContain('januari 2027');

    $page->click('[data-testid="saved"] a');
    expensesWait($page, "document.querySelector('[data-entry=\"Bok\"]')");
    expect($page->script('location.pathname'))->toEndWith('/personal/expenses/2027-01');
})->with([375, 1280]);

it('shows the page of someone who shares it, with nothing to change', function (string $reader, int $width, string $locale): void {
    expensesExample($this);
    $this->home->entry($this->alex, 30000, '2026-12-14');
    PersonalShares::set($this->sam, $this->{$reader}, ShareLevel::All);

    expensesSignIn($this, $this->{$reader}, $locale);
    $page = expensesPage(visit('/personal/shared'), $width);
    $page->click('[data-person="Sam"] a[href$="/expenses"]');
    expensesWait($page, "document.querySelector('[data-testid=\"total\"]')");
    $page->script(pageRenderedScript());
    expensesShot($page, "shared-{$reader}-{$width}-{$locale}");

    expect($page->script("document.querySelector('h1').innerText"))->toBe('Sam')
        ->and($page->script(EXPENSES_CHANGES))->toBe(0)
        ->and($page->script("document.querySelectorAll('[data-entry=\"Veckohandling\"]').length"))->toBe(1)
        ->and($page->script("document.querySelectorAll('[data-entry=\"Middag\"]').length"))->toBe($reader === 'alex' ? 2 : 0)
        ->and($page->script("document.querySelectorAll('[data-sum=\"ledger\"]').length"))->toBe($reader === 'alex' ? 0 : 1)
        ->and($page->script("document.querySelectorAll('[data-testid=\"explanation\"]').length"))->toBe($reader === 'alex' ? 1 : 0)
        ->and($page->script(EXPENSES_FITS))->toBeTrue();

    $page->click('main nav a[href$="/months"]');
    expensesWait($page, "document.querySelector('[data-testid=\"month-figures\"]')");
    expensesShot($page, "shared-month-{$reader}-{$width}-{$locale}");
    expect($page->script(EXPENSES_CHANGES))->toBe(0)
        ->and($page->script(EXPENSES_FITS))->toBeTrue();
    $page->assertNoSmoke();
})->with(['alex', 'kim'])->with('sizes and languages');

it('says that what is left is before the expenses while they are not shown', function (int $width): void {
    expensesExample($this);
    PersonalShares::set($this->sam, $this->kim, ShareLevel::All);
    PersonalShare::query()->update(['includes_expenses' => null]);

    expensesSignIn($this, $this->kim);
    $page = expensesPage(visit("/personal/shared/{$this->sam->id}/months"), $width);
    expensesShot($page, "shared-before-{$width}");

    expect(expensesText($page, '[data-testid="month-figures"]'))->toContain('Kvar före utgifter')
        ->and($page->script("document.querySelectorAll('main a[href*=\"/expenses\"]').length"))->toBe(0)
        ->and(expensesText($page))->not->toContain('Utgifter')->not->toContain('Skuldboken');
})->with([375, 1280]);

it('says what a shared expense was paid with afterwards, and takes it back', function (int $width): void {
    $this->home->card();
    $this->home->entry($this->sam);
    // One that someone else paid has nothing to say about it.
    $this->home->entry($this->alex, 80000, '2026-12-15');

    expensesSignIn($this, $this->sam);
    $page = expensesPage(visit('/personal/expenses'), $width);
    expect($page->script("document.querySelectorAll('[data-testid=\"mark-entry\"]').length"))->toBe(1);

    foreach (['Kortet' => 'true', 'konto eller kontanter' => 'false'] as $choice => $marked) {
        $page->click('[data-testid="mark-entry"]');
        expensesWait($page, "document.querySelector('#entry-card')");
        expensesShot($page, "mark-{$width}");
        expect($page->script(EXPENSES_DIALOG_FITS))->toBeTrue();
        $page->click('#entry-card');
        $page->click('[role="option"]:has-text("'.$choice.'")');
        $page->click('[data-testid="save-card"]');
        expensesWait($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('main').innerText.includes('betald med Kortet') === {$marked}");
    }
})->with([375, 1280]);

it('puts a payment, a debt and a one-off line in a category', function (int $width): void {
    $this->home->household->categories()->where('name', 'Skulder')->update(['key' => DefaultCategories::DEBTS]);
    $payment = PersonalHome::payment($this->sam, 'Gym', 30000);
    $debt = PersonalHome::debt($this->sam);
    $this->home->open();
    $line = $this->actingAs($this->sam)->postJson('/api/v1/me/personal/months/2026-12/lines', ['name' => 'Present', 'direction' => 'out', 'amount_minor' => 45000, 'currency' => 'SEK']);
    $line->assertCreated();

    expensesSignIn($this, $this->sam);
    $page = expensesPage(visit('/personal/payments'), $width);
    $page->click('[data-payment="Gym"] button:has-text("Ändra")');
    expensesWait($page, "document.querySelector('#payment-category')");
    $page->click('#payment-category');
    $page->click('[role="option"]:has-text("Hälsa")');
    expensesShot($page, "payment-category-{$width}");
    $page->click('[data-testid="save-payment"]');
    expensesWait($page, "!document.querySelector('[role=\"dialog\"]')");
    expect($payment->refresh()->category_id)->toBe($this->categories['Hälsa']);

    $page = expensesPage(visit('/personal/months'), $width);
    $page->click('[data-line="Present"] [data-testid="edit-line"]');
    expensesWait($page, "document.querySelector('#personal-line-category')");
    $page->click('#personal-line-category');
    $page->click('[role="option"]:has-text("Övrigt")');
    $page->click('[data-testid="save-line"]');
    expensesWait($page, "!document.querySelector('[role=\"dialog\"]')");
    expect(PersonalMonth::query()->sole()->lines()->where('name', 'Present')->sole()->category_id)->toBe($this->categories['Övrigt']);

    // The line of a payment has none of its own.
    $page->click('[data-line="Gym"] [data-testid="edit-line"]');
    expensesWait($page, "document.querySelector('#personal-actual')");
    expect($page->script("document.querySelectorAll('#personal-line-category').length"))->toBe(0);

    $page = expensesPage(visit("/personal/debts/{$debt->id}"), $width);
    $page->click('[data-testid="edit-debt"]');
    expensesWait($page, "document.querySelector('#debt-category')");
    $page->click('#debt-category');
    $page->click('[role="option"]:has-text("Boende")');
    $page->click('[data-testid="save-debt"]');
    expensesWait($page, "!document.querySelector('[role=\"dialog\"]')");
    expect($debt->refresh()->category_id)->toBe($this->categories['Boende']);
})->with([375, 1280]);
