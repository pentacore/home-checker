<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Categories\Category;
use App\Categories\CategoryEditor;
use App\Costs\CostItem;
use App\Costs\CostMonthLine;
use App\Costs\MonthStatus;
use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\PaymentDirection;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Tests\Support\PersonalHome;
use Tests\Support\SpendingHome;
use Tests\Support\StatisticsFixtures;

/*
 * Choosing categories, the household's list of them and its picture by category, on a phone and on a wide screen: that they
 * fit, that a choice is saved as it is made and told, and that what is refused or lost shows what is saved.
 */

const CATEGORIES_FIT = 'document.documentElement.scrollWidth <= window.innerWidth';

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 404)]);

    $this->home = SpendingHome::make();
    $this->household = $this->home->household;
    $this->sam = $this->home->sam;
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Kim']);
    $this->kim->contributions()->delete();
    $this->categories = [];

    foreach (['Boende', 'Mat', 'Transport', 'Hälsa', 'Nöjen', 'Abonnemang'] as $order => $name) {
        $this->categories[$name] = Category::factory()->for($this->household)->create(['name' => $name, 'sort_order' => $order + 1])->id;
    }

    $this->cost = $this->household->costItems()->sole();
    $this->cost->update(['name' => 'Avgift']);

    $this->gym = PersonalHome::payment($this->sam, 'Gym', 39900);
    PersonalHome::payment($this->sam, 'Tidning', 12900)->update(['category_id' => $this->categories['Nöjen']]);
    PersonalHome::debt($this->sam, 'Billån');
});

/** The months of the household: November closed, with a line made by hand, and the present one open. */
function categoriesMonths(mixed $test): void
{
    $lines = fn (int $food): array => [
        ['name' => 'Avgift', 'group' => 'Boende', 'base' => 1200000, 'item' => $test->cost],
        ['name' => 'Matkasse', 'group' => 'Mat', 'base' => $food, 'savings' => 50000],
        ['name' => 'Målning', 'group' => 'Övrigt', 'base' => 250000],
    ];
    StatisticsFixtures::month($test->household, '2026-08', $lines(310000));
    StatisticsFixtures::month($test->household, '2026-10', $lines(420000));
    StatisticsFixtures::month($test->household, '2026-11', $lines(500000));
    StatisticsFixtures::month($test->household, '2026-12', $lines(450000), ['open' => true]);
}

function categoriesColour(mixed $test): void
{
    $test->cost->update(['category_id' => $test->categories['Boende']]);
    CostMonthLine::query()->where('item_name', 'Matkasse')->update(['category_id' => $test->categories['Mat']]);
}

/** Signs someone in, with everyone's language set. */
function categoriesSignIn(mixed $test, User $user, string $locale = 'sv'): void
{
    User::query()->update(['locale' => $locale]);
    $test->actingAs($user->refresh())->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()]);
}

function categoriesPage(mixed $visit, int $width = 375, string $scheme = 'light'): mixed
{
    $page = ($scheme === 'dark' ? $visit->inDarkMode() : $visit)->resize($width, 812)->assertNoSmoke();
    $page->script(pageRenderedScript());

    return $page;
}

function categoriesWait(mixed $page, string $condition): void
{
    $page->script(waitUntilScript($condition));
}

function categoriesText(mixed $page, string $selector = 'main'): string
{
    return (string) $page->script('document.querySelector('.json_encode($selector, JSON_THROW_ON_ERROR).').innerText.replace(/\s+/g, " ").trim()');
}

function categoriesShot(mixed $page, string $name): void
{
    categoriesWait($page, 'document.getAnimations().every((animation) => animation.playState !== "running")');
    $page->screenshot(! $page->script("document.querySelector('[role=\"dialog\"]') !== null"), "categories-{$name}");
}

/** Chooses in a field; the list is closed again when it is done. */
function categoriesChoose(mixed $page, string $field, string $choice): void
{
    $page->click($field);
    $page->click("[role=\"option\"]:has-text(\"{$choice}\")");
    categoriesWait($page, "!document.querySelector('[role=\"option\"]')");
}

/** Waits for what a row says of its choice. */
function categoriesTold(mixed $page, string $row, string $status): string
{
    categoriesWait($page, "document.querySelector('[data-row=\"{$row}\"] [data-status=\"{$status}\"]')");

    return categoriesText($page, "[data-row=\"{$row}\"] [data-status]");
}

/** Keeps what changes something, with its body, in `window.sent`; and does with it what is asked: `hold`, `hold the answer`, `lose` the answer. */
function categoriesWatch(mixed $page, string $do = ''): void
{
    $page->script(<<<JS
        (() => {
            const { open, send } = XMLHttpRequest.prototype;
            const held = [];
            window.sent = [];
            window.whatToDo = '{$do}';
            window.changed = [];
            window.letGo = () => { window.whatToDo = ''; held.splice(0).forEach((go) => go()); };
            XMLHttpRequest.prototype.open = function (method, url, ...rest) {
                this.changes = method.toUpperCase() !== 'GET';

                if (this.changes) {
                    window.changed.push(new URL(url, location.href).pathname);
                    this.addEventListener('load', (event) => {
                        // The server has done it, but the answer waits. A sign-in and a sign-out go on.
                        if (window.whatToDo === 'hold the answer' && String(url).includes('/api/')) {
                            event.stopImmediatePropagation();
                            held.push(() => this.dispatchEvent(new ProgressEvent('load')));

                            return;
                        }

                        if (window.whatToDo !== 'lose' && !window.loseHeld) {
                            return;
                        }

                        event.stopImmediatePropagation();
                        this.dispatchEvent(new ProgressEvent('error'));
                    });
                }

                return open.call(this, method, url, ...rest);
            };
            XMLHttpRequest.prototype.send = function (body) {
                if (this.changes) {
                    window.sent.push(typeof body === 'string' ? JSON.parse(body) : null);
                }

                if (this.changes && window.whatToDo === 'hold') {
                    held.push(() => send.call(this, body));
                } else {
                    send.call(this, body);
                }
            };
        })()
        JS);
}

it('saves a category as it is chosen, for what is private and what is shared', function (int $width, string $locale, string $scheme): void {
    categoriesMonths($this);
    $sv = $locale === 'sv';
    categoriesSignIn($this, $this->sam, $locale);
    $page = categoriesPage(visit('/personal/categories'), $width, $scheme);
    categoriesShot($page, "choose-{$width}-{$locale}");

    expect(categoriesText($page, '[data-testid="household"]'))
        ->toContain($sv ? 'alla förvaltare ser vad du väljer här, och det hamnar i historiken' : 'every manager sees what you choose here, and it is written in the history')
        ->and(categoriesText($page, '[data-testid="own"]'))->not->toContain('Avgift')
        ->and($page->script("[...document.querySelectorAll('[data-testid=\"own\"] [data-row]')].map((row) => row.dataset.row)"))->toBe(['Gym', 'Tidning', 'Billån'])
        ->and($page->script(CATEGORIES_FIT))->toBeTrue();

    categoriesChoose($page, '[data-row="Gym"] button', 'Hälsa');
    expect(categoriesTold($page, 'Gym', 'saved'))->toBe($sv ? 'Sparat: Hälsa' : 'Saved: Hälsa')
        ->and($this->gym->refresh()->category_id)->toBe($this->categories['Hälsa'])
        ->and(categoriesText($page, '[data-testid="announcement"]'))->toBe($sv ? 'Gym: Sparat: Hälsa' : 'Gym: Saved: Hälsa')
        // It stays where it was, though it would be sorted among those with a category.
        ->and($page->script("document.querySelector('[data-row]').dataset.row"))->toBe('Gym');

    categoriesChoose($page, '[data-row="Avgift"] button', 'Boende');
    categoriesTold($page, 'Avgift', 'saved');
    expect($this->cost->refresh()->category_id)->toBe($this->categories['Boende']);

    // A line of a closed month.
    $line = CostMonthLine::query()->where('item_name', 'Målning')->whereHas('month', fn (Builder $month) => $month->where('month', '2026-11-01'))->sole();
    $field = "#category-householdLines-{$line->id}";
    categoriesChoose($page, $field, 'Boende');
    categoriesWait($page, "document.querySelector('{$field}').closest('li').querySelector('[data-status=\"saved\"]')");
    expect($line->refresh()->category_id)->toBe($this->categories['Boende'])
        ->and($page->script(CATEGORIES_FIT))->toBeTrue();
    categoriesShot($page, "chosen-{$width}-{$locale}");
    $page->assertNoSmoke();
})->with([[375, 'sv', 'light'], [375, 'en', 'dark'], [1280, 'sv', 'light'], [1280, 'en', 'dark']]);

it('shows a contributor nothing of the household', function (): void {
    PersonalHome::payment($this->kim, 'Kims telefon', 19900);
    categoriesSignIn($this, $this->kim);
    $page = categoriesPage(visit('/personal/categories'));
    categoriesShot($page, 'choose-contributor-375-sv');

    expect($page->script("[...document.querySelectorAll('[data-row]')].map((row) => row.dataset.row)"))->toBe(['Kims telefon'])
        ->and($page->script("document.querySelector('[data-testid=\"household\"]')"))->toBeNull()
        ->and($page->script("[...document.querySelectorAll('main a')].map((link) => new URL(link.href).pathname)"))->toBe(['/personal/expenses']);

    categoriesChoose($page, '[data-row="Kims telefon"] button', 'Abonnemang');
    categoriesTold($page, 'Kims telefon', 'saved');
    expect($this->kim->personalPayments()->sole()->category_id)->toBe($this->categories['Abonnemang']);
});

it("saves a category for a line in one's own closed month", function (): void {
    $this->travelTo('2026-11-20 10:00:00');
    $months = resolve(PersonalMonthEditor::class);
    $month = $months->open($this->sam, PersonalHome::month('2026-11'));
    $line = PersonalMonthLine::factory()->for($month, 'month')->create(['name' => 'Present', 'direction' => PaymentDirection::Out, 'personal_payment_id' => null]);
    $months->close($month, true);
    $this->travelTo('2026-12-17 10:00:00');

    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/categories'));
    expect(categoriesText($page, '[data-testid="own"]'))->toContain('Engångsrader i Min månad')->toContain('november 2026');

    categoriesChoose($page, '[data-row="Present"] button', 'Nöjen');
    expect(categoriesTold($page, 'Present', 'saved'))->toBe('Sparat: Nöjen')
        ->and($line->refresh()->category_id)->toBe($this->categories['Nöjen'])
        ->and($month->refresh()->status)->toBe(MonthStatus::Closed);
});

it('ends with the last of quick changes', function (): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/categories'));
    categoriesWatch($page, 'hold');
    categoriesChoose($page, '[data-row="Gym"] button', 'Hälsa');
    categoriesWait($page, 'window.sent.length === 1');
    categoriesChoose($page, '[data-row="Gym"] button', 'Transport');
    categoriesChoose($page, '[data-row="Gym"] button', 'Nöjen');
    expect(categoriesTold($page, 'Gym', 'saving'))->toBe('Sparar …')
        ->and(categoriesText($page, '[data-row="Gym"] button'))->toBe('Nöjen');

    $page->script('window.letGo()');
    expect(categoriesTold($page, 'Gym', 'saved'))->toBe('Sparat: Nöjen')
        ->and($page->script('window.sent.map((body) => body.category_id)'))->toBe([$this->categories['Hälsa'], $this->categories['Nöjen']])
        ->and($this->gym->refresh()->category_id)->toBe($this->categories['Nöjen']);
});

it('puts back what is saved when a choice is refused, and says why', function (int $width): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/categories'), $width);
    // Somebody else takes the category away while the page is open.
    resolve(CategoryEditor::class)->remove(Category::query()->findOrFail($this->categories['Transport']));
    categoriesChoose($page, '[data-row="Tidning"] button', 'Transport');

    expect(categoriesTold($page, 'Tidning', 'failed'))->toStartWith('Sparades inte. ')
        ->and(categoriesText($page, '[data-row="Tidning"] button'))->toBe('Nöjen')
        ->and(categoriesText($page, '[data-testid="announcement"]'))->toStartWith('Tidning: Sparades inte.')
        ->and($page->script(CATEGORIES_FIT))->toBeTrue();
    categoriesShot($page, "refused-{$width}-sv");

    // The page has been read again, so it is not offered any longer.
    $page->click('[data-row="Gym"] button');
    categoriesWait($page, "document.querySelector('[role=\"option\"]')");
    expect($page->script("[...document.querySelectorAll('[role=\"option\"]')].map((option) => option.innerText.trim())"))->toBe(['Utan kategori', 'Boende', 'Mat', 'Hälsa', 'Nöjen', 'Abonnemang', 'Ny kategori…']);
})->with([375, 1280]);

it('finishes a choice when the page is left, and shows it on the next page and on the way back', function (): void {
    $this->home->open();
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/categories'));
    categoriesWatch($page, 'hold');
    categoriesChoose($page, '[data-row="Gym"] button', 'Hälsa');
    categoriesWait($page, 'window.sent.length === 1');
    expect($page->script("(() => { const event = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(event); return event.defaultPrevented; })()"))->toBeTrue();

    $page->click('main a[href$="/personal/expenses"]');
    categoriesWait($page, "location.pathname === '/personal/expenses' && document.querySelector('[data-bar=\"uncategorised\"]')");
    // What is typed there is kept when the page is read again.
    $page->press('Lägg till utgift');
    categoriesWait($page, "document.querySelector('#expense-what')");
    $page->type('#expense-what', 'Lunch');
    expect($this->gym->refresh()->category_id)->toBeNull();

    $page->script('window.letGo()');
    categoriesWait($page, "document.querySelector('[data-bar=\"{$this->categories['Hälsa']}\"]')");
    expect($this->gym->refresh()->category_id)->toBe($this->categories['Hälsa'])
        ->and($page->script("document.querySelector('#expense-what').value"))->toBe('Lunch')
        ->and($page->script("document.querySelector('[data-sonner-toast]')"))->toBeNull()
        ->and($page->script("(() => { const event = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(event); return event.defaultPrevented; })()"))->toBeFalse();

    $page->script('window.history.back()');
    categoriesWait($page, "location.pathname === '/personal/categories' && document.querySelector('[data-row=\"Gym\"] button')?.innerText.trim() === 'Hälsa'");
    $page->wait(1);
    expect(categoriesText($page, '[data-row="Gym"] button'))->toBe('Hälsa');
});

it('tells on the next page that a choice was not saved', function (int $width, string $do, string $told, ?string $saved): void {
    $this->home->open();
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/categories'), $width);
    categoriesWatch($page, 'hold');
    categoriesChoose($page, '[data-row="Tidning"] button', 'Transport');
    categoriesWait($page, 'window.sent.length === 1');
    $page->click('main a[href$="/personal/expenses"]');
    categoriesWait($page, "location.pathname === '/personal/expenses' && document.querySelector('[data-bar]')");

    if ($do === 'refuse') {
        resolve(CategoryEditor::class)->remove(Category::query()->findOrFail($this->categories['Transport']));
    } else {
        $page->script('window.loseHeld = true');
    }

    $page->script('window.letGo()');
    categoriesWait($page, "document.querySelector('[data-sonner-toast]')");
    expect(categoriesText($page, '[data-sonner-toast]'))->toBe($told)
        ->and($page->script("document.querySelector('[data-sonner-toast]').closest('[aria-live=\"polite\"]') !== null"))->toBeTrue()
        ->and($page->script(CATEGORIES_FIT))->toBeTrue();
    $page->wait(1);
    $page->screenshot(false, "categories-toast-{$do}-{$width}-sv");

    $page->script('window.history.back()');
    categoriesWait($page, "location.pathname === '/personal/categories' && document.querySelector('[data-row=\"Tidning\"] button')?.innerText.trim() === '{$saved}'");
    $page->wait(1);
    expect(categoriesText($page, '[data-row="Tidning"] button'))->toBe($saved);
})->with([
    [375, 'refuse', 'Kategorin för Tidning sparades inte.', 'Nöjen'],
    [1280, 'refuse', 'Kategorin för Tidning sparades inte.', 'Nöjen'],
    [375, 'lose', 'Kategorin för Tidning kan ha sparats.', 'Transport'],
]);

it('sends nothing of someone who has signed out as the next person, and tells them nothing', function (string $next, string $path): void {
    $this->alex = $this->home->alex;
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/categories'), 1280);
    categoriesWatch($page, 'hold the answer');
    categoriesChoose($page, '[data-row="Gym"] button', 'Hälsa');
    categoriesWait($page, 'window.changed.length === 1');
    // These wait for the first one: a private payment, and a cost that both may change.
    categoriesChoose($page, '[data-row="Gym"] button', 'Nöjen');
    categoriesChoose($page, '[data-row="Avgift"] button', 'Boende');
    $page->wait(1);
    $page->script(<<<'JS'
        (() => {
            window.toasts = [];
            new MutationObserver(() => document.querySelectorAll('[data-sonner-toast]').forEach((toast) => window.toasts.push(toast.innerText)))
                .observe(document.documentElement, { subtree: true, childList: true });
        })()
        JS);

    $page->click('[data-test="sidebar-menu-button"]')->click('[data-test="logout-button"]');
    categoriesWait($page, "location.pathname === '/login' && document.querySelector('#email')");
    $page->type('#email', $this->{$next}->email)->type('#password', 'password')->click('[data-test="login-button"]');
    categoriesWait($page, "document.querySelector('[data-test=\"sidebar-menu-button\"]')");
    $page->click("[data-sidebar=\"content\"] a[href=\"{$path}\"]");
    categoriesWait($page, "location.pathname === '{$path}'");
    $page->script('window.letGo()');
    $page->wait(2);

    expect($page->script('window.toasts'))->toBe([])
        ->and($page->script("document.body.innerText.includes('Gym')"))->toBeFalse()
        ->and($page->script('window.changed.filter((path) => path.includes("/api/")).length'))->toBe(1)
        ->and($page->script("(() => { const event = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(event); return event.defaultPrevented; })()"))->toBeFalse()
        // The one that was sent before the sign-out is done; the others are not.
        ->and($this->gym->refresh()->category_id)->toBe($this->categories['Hälsa'])
        ->and($this->cost->refresh()->category_id)->toBeNull()
        ->and(Audit::query()->where('user_id', $this->{$next}->id)->where('event', 'updated')->count())->toBe(0);
})->with([['alex', '/personal/expenses'], ['alex', '/ledger'], ['kim', '/personal/expenses']]);

it('says that a choice is not saved after a new sign-in in another window', function (int $width): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/categories'), $width);
    $page->script("document.cookie = 'sign_in_mark=again; path=/'; window.isSameDocument = true");
    categoriesChoose($page, '[data-row="Gym"] button', 'Hälsa');
    categoriesWait($page, "document.querySelector('[data-testid=\"reload-page\"]')");
    $page->screenshot(false, "categories-signed-in-again-{$width}");

    expect($page->script("document.querySelector('[data-row=\"Gym\"]').innerText"))->toContain('Sparades inte. Du har loggat in på nytt.')
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue()
        ->and($this->gym->refresh()->category_id)->toBeNull();

    $page->click('[data-testid="reload-page"]');
    categoriesWait($page, "!window.isSameDocument && document.querySelector('[data-row=\"Gym\"] button')");
    categoriesChoose($page, '[data-row="Gym"] button', 'Hälsa');
    categoriesWait($page, "document.querySelector('[data-row=\"Gym\"]').innerText.includes('Sparat')");
    expect($this->gym->refresh()->category_id)->toBe($this->categories['Hälsa']);
})->with([375, 1280]);

it('never sends a private expense that waited to be saved as the next person', function (string $next): void {
    $this->alex = $this->home->alex;
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/payments'), 1280);
    categoriesWatch($page, 'hold the answer');
    $page->script('window.isSameDocument = true');

    foreach (['Smyckesskrinet', 'Halsbandet'] as $what) {
        $page->click('[data-sidebar="content"] a[href="/personal/expenses"]');
        categoriesWait($page, "document.querySelector('[data-testid=\"add-expense\"]')");
        $page->click('[data-testid="add-expense"]');
        categoriesWait($page, "document.querySelector('#expense-amount')");
        $page->type('#expense-amount', '618,27')->type('#expense-what', $what);
        $page->keys('#expense-what', 'Enter');
        // The form stays while it saves, and goes with the page.
        $page->wait(1);
        $page->script('history.back()');
        categoriesWait($page, "location.pathname === '/personal/payments' && !document.querySelector('#expense-amount')");
    }

    expect($page->script('window.changed'))->toBe(['/api/v1/me/personal/expenses']);
    $page->script(<<<'JS'
        (() => {
            window.shown = false;
            new MutationObserver(() => { window.shown ||= /Smyckesskrinet|Halsbandet|618,27/.test(document.body.innerText); })
                .observe(document.documentElement, { subtree: true, childList: true, characterData: true });
        })()
        JS);

    $page->click('[data-test="sidebar-menu-button"]')->click('[data-test="logout-button"]');
    categoriesWait($page, "location.pathname === '/login' && document.querySelector('#email')");
    $page->type('#email', $this->{$next}->email)->type('#password', 'password')->click('[data-test="login-button"]');
    categoriesWait($page, "document.querySelector('[data-test=\"sidebar-menu-button\"]')");
    $page->click('[data-sidebar="content"] a[href="/personal/expenses"]');
    categoriesWait($page, "document.querySelector('[data-testid=\"add-expense\"]')");
    // The server of the tests is one application, whose guards would go on with the first one who asked the API.
    Auth::forgetGuards();
    $page->script('window.letGo()');
    $page->wait(2);

    expect($page->script('window.isSameDocument'))->toBeTrue()
        ->and(PersonalExpense::query()->pluck('user_id', 'description')->all())->toBe(['Smyckesskrinet' => $this->sam->id])
        ->and($page->script('window.changed.filter((path) => path.includes("/api/"))'))->toBe(['/api/v1/me/personal/expenses'])
        ->and($page->script('window.shown'))->toBeFalse();

    // The next person's own is saved as ever.
    $page->click('[data-testid="add-expense"]');
    categoriesWait($page, "document.querySelector('#expense-amount')");
    $page->type('#expense-amount', '49,50')->type('#expense-what', 'Kaffe');
    $page->keys('#expense-what', 'Enter');
    categoriesWait($page, "!document.querySelector('[role=\"dialog\"]') && document.body.innerText.includes('Kaffe')");
    expect(PersonalExpense::query()->where('description', 'Kaffe')->sole()->user_id)->toBe($this->{$next}->id);
})->with(['another manager' => 'alex', 'a contributor' => 'kim']);

it('tells of a choice that was not saved on the first page that has room for it', function (): void {
    User::query()->update(['locale' => 'sv']);
    // The password has not been confirmed.
    $this->actingAs($this->sam->refresh());
    $page = categoriesPage(visit('/personal/categories'), 1280);
    categoriesWatch($page, 'hold');
    categoriesChoose($page, '[data-row="Tidning"] button', 'Transport');
    categoriesWait($page, 'window.sent.length === 1');
    $page->click('main a[href$="/settings/categories"]');
    categoriesWait($page, "location.pathname === '/settings/categories'");
    $page->click('main a[href$="/settings/api-tokens"]');
    categoriesWait($page, "document.querySelector('#password') && !document.querySelector('[data-sidebar]')");
    resolve(CategoryEditor::class)->remove(Category::query()->findOrFail($this->categories['Transport']));
    $page->script('window.letGo()');
    $page->wait(1);
    $page->type('#password', 'password')->click('[data-test="confirm-password-button"]');
    categoriesWait($page, "document.querySelector('[data-sonner-toast]')");

    expect(categoriesText($page, '[data-sonner-toast]'))->toBe('Kategorin för Tidning sparades inte.')
        ->and($page->script("document.querySelectorAll('[data-sonner-toast]').length"))->toBe(1);
});

it('lets the page go when somebody else has signed in, although a choice is not saved', function (): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/categories'));
    categoriesWatch($page, 'hold');
    categoriesChoose($page, '[data-row="Gym"] button', 'Hälsa');
    categoriesWait($page, 'window.sent.length === 1');
    // This listener is the last, so it knows whether the browser is to ask.
    $page->script("window.addEventListener('beforeunload', (event) => sessionStorage.setItem('asked', String(event.defaultPrevented))); window.isSameDocument = true; document.cookie = 'sign_in_mark=another; path=/'");
    // As when the person comes back to the tab.
    $page->script("setTimeout(() => document.dispatchEvent(new Event('visibilitychange')), 0)");
    categoriesWait($page, "!window.isSameDocument && document.querySelector('[data-row=\"Gym\"]')");
    expect($page->script("sessionStorage.getItem('asked')"))->toBe('false')
        ->and($page->script('document.body.style.opacity'))->toBe('');
});

it('goes on from the first new row when all are shown', function (): void {
    foreach (range(1, 25) as $number) {
        PersonalHome::payment($this->sam, sprintf('Avtal %02d', $number), 10000);
    }

    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/categories'));
    $page->click('[data-testid="show-all"]');
    categoriesWait($page, "document.querySelectorAll('[data-testid=\"own\"] section:first-of-type [data-row]').length === 27");
    expect($page->script("document.activeElement.closest('[data-row]')?.dataset.row"))->toBe('Avtal 21');
});

it('says that a choice is saved when only the answer was lost', function (): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/categories'));
    categoriesWatch($page, 'lose');
    categoriesChoose($page, '[data-row="Gym"] button', 'Hälsa');

    expect(categoriesTold($page, 'Gym', 'saved'))->toBe('Sparat: Hälsa')
        ->and($this->gym->refresh()->category_id)->toBe($this->categories['Hälsa'])
        ->and($page->script('window.sent.length'))->toBe(1);
});

it('is there from the page for expenses', function (): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/expenses'));
    $this->home->open();
    $page->navigate('/personal/expenses');
    $page->script(pageRenderedScript());
    categoriesWait($page, "document.querySelector('[data-bar=\"uncategorised\"]')");
    categoriesShot($page, 'link-375-sv');
    expect($page->script("document.querySelector('[data-bar=\"uncategorised\"]').closest('li').querySelector('a').innerText.trim()"))->toBe('Välj kategorier');

    $page->click('[data-testid="choose-categories"]');
    categoriesWait($page, "location.pathname === '/personal/categories' && document.querySelector('[data-row=\"Gym\"]')");
});

it('adds, renames, moves, removes and brings back a category', function (int $width, string $locale, string $scheme): void {
    $sv = $locale === 'sv';
    $this->gym->update(['category_id' => $this->categories['Transport']]);
    categoriesSignIn($this, $this->sam, $locale);
    $page = categoriesPage(visit('/settings/categories'), $width, $scheme);
    $names = "[...document.querySelectorAll('[data-testid=\"categories\"] [data-category]')].map((row) => row.dataset.category)";
    expect($page->script(CATEGORIES_FIT))->toBeTrue()
        ->and(categoriesText($page, '[data-testid="count"]'))->toBe($sv ? '6 av högst 50' : '6 of at most 50');

    // Taken, in other letters.
    $page->type('#category-name', 'mat')->press($sv ? 'Lägg till' : 'Add');
    categoriesWait($page, "document.querySelector('#category-name-error').innerText.trim() !== ''");
    expect($this->household->categories()->count())->toBe(6);
    categoriesShot($page, "settings-taken-{$width}-{$locale}");
    $page->clear('#category-name')->type('#category-name', 'Resor')->press($sv ? 'Lägg till' : 'Add');
    categoriesWait($page, "{$names}.includes('Resor')");
    expect(categoriesText($page, '[data-testid="told"]'))->toBe($sv ? 'Resor är tillagd.' : 'Resor is added.')
        ->and($page->script("document.querySelector('#category-name').value"))->toBe('');

    // Two steps up, quicker than they are saved; the focus stays on the button.
    $up = "[data-move=\"{$this->household->categories()->firstWhere('name', 'Resor')->id}:-1\"]";
    $page->click($up)->click($up);
    categoriesWait($page, "{$names}.join() === 'Boende,Mat,Transport,Hälsa,Resor,Nöjen,Abonnemang'");
    expect($page->script("document.activeElement === document.querySelector('{$up}')"))->toBeTrue()
        ->and(categoriesText($page, '[data-testid="told"]'))->toBe($sv ? 'Resor är nummer 5 av 7.' : 'Resor is number 5 of 7.');
    $page->wait(1);
    expect($this->household->categories()->pluck('name')->all())->toBe(['Boende', 'Mat', 'Transport', 'Hälsa', 'Resor', 'Nöjen', 'Abonnemang'])
        ->and($page->script("{$names}.join()"))->toBe('Boende,Mat,Transport,Hälsa,Resor,Nöjen,Abonnemang');

    // To the top, where the button is of no use any longer.
    $down = "[data-move=\"{$this->categories['Mat']}:1\"]";
    $page->click("[data-move=\"{$this->categories['Mat']}:-1\"]");
    categoriesWait($page, "document.activeElement === document.querySelector('{$down}')");

    $page->click('[data-category="Nöjen"] [data-testid="rename"]');
    categoriesWait($page, "document.querySelector('#category-new-name')?.value === 'Nöjen'");
    $page->clear('#category-new-name')->type('#category-new-name', 'Hälsa')->click('[data-testid="save-name"]');
    categoriesWait($page, "document.querySelector('#category-new-name-error').innerText.trim() !== ''");
    $page->clear('#category-new-name')->type('#category-new-name', 'Fritid')->click('[data-testid="save-name"]');
    categoriesWait($page, "!document.querySelector('[role=\"dialog\"]') && {$names}.includes('Fritid')");
    expect(categoriesText($page, '[data-testid="told"]'))->toBe($sv ? 'Nöjen heter nu Fritid.' : 'Nöjen is now called Fritid.');

    $page->click('[data-category="Transport"] [data-testid="remove"]');
    categoriesWait($page, "document.querySelector('[data-testid=\"confirm-delete\"]')");
    expect(categoriesText($page, '[role="dialog"]'))->toContain($sv ? 'Kan inte väljas mer. Det som redan har kategorin behåller den.' : 'Cannot be chosen any more. What already has the category keeps it.');
    categoriesShot($page, "settings-remove-{$width}-{$locale}");
    $page->click('[data-testid="confirm-delete"]');
    categoriesWait($page, "document.querySelector('[data-testid=\"removed\"] [data-category=\"Transport\"]') && !document.querySelector('[role=\"dialog\"]')");
    expect($this->gym->refresh()->category_id)->toBe($this->categories['Transport'])
        ->and($page->script(CATEGORIES_FIT))->toBeTrue();
    categoriesShot($page, "settings-{$width}-{$locale}");

    $page->click('[data-testid="removed"] [data-category="Transport"] button');
    categoriesWait($page, "{$names}.at(-1) === 'Transport'");
    categoriesWait($page, "document.activeElement?.tagName === 'H2'");
    expect(categoriesText($page, '[data-testid="told"]'))->toBe($sv ? 'Transport kan väljas igen.' : 'Transport can be chosen again.');
    $page->assertNoSmoke();
})->with([[375, 'sv', 'light'], [1280, 'en', 'dark'], [375, 'en', 'dark'], [1280, 'sv', 'light']]);

it('says that a removed category is back when its name is added, and that there is room for no more', function (): void {
    resolve(CategoryEditor::class)->remove(Category::query()->findOrFail($this->categories['Transport']));
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/settings/categories'));
    $page->type('#category-name', 'transport')->press('Lägg till');
    categoriesWait($page, "document.querySelector('[data-testid=\"told\"]').innerText.trim() !== ''");
    expect(categoriesText($page, '[data-testid="told"]'))->toBe('Transport var borttagen och är tillbaka.');

    Category::factory()->for($this->household)->count(44)->sequence(fn ($sequence): array => ['name' => 'Kategori '.$sequence->index, 'sort_order' => 100 + $sequence->index])->create();
    $page->type('#category-name', 'En till')->press('Lägg till');
    categoriesWait($page, "document.querySelector('[data-testid=\"add-category\"] [data-testid=\"api-action-alert\"]')");
    expect(categoriesText($page, '[data-testid="add-category"] [data-testid="api-action-alert"]'))->toContain('högst 50');
});

it('loses nothing when two change the list, and shows what is saved', function (): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/settings/categories'));
    // Alex adds one, renames one and removes one meanwhile.
    $editor = resolve(CategoryEditor::class);
    $editor->create($this->household, 'Resor');
    $editor->rename(Category::query()->findOrFail($this->categories['Boende']), 'Hem');
    $editor->remove(Category::query()->findOrFail($this->categories['Hälsa']));

    $names = "[...document.querySelectorAll('[data-testid=\"categories\"] [data-category]')].map((row) => row.dataset.category).join()";

    $page->click("[data-move=\"{$this->categories['Mat']}:-1\"]");
    categoriesWait($page, "{$names} === 'Mat,Hem,Transport,Nöjen,Abonnemang,Resor'");
    expect($this->household->categories()->whereNull('removed_at')->pluck('name')->all())->toBe(['Mat', 'Hem', 'Transport', 'Nöjen', 'Abonnemang', 'Resor']);

    // One that somebody has removed has no place: the list goes back, and it is told.
    $editor->remove(Category::query()->findOrFail($this->categories['Nöjen']));
    $page->click("[data-move=\"{$this->categories['Nöjen']}:-1\"]");
    categoriesWait($page, "{$names} === 'Mat,Hem,Transport,Abonnemang,Resor' && document.querySelector('[data-testid=\"api-action-alert\"]')");
    categoriesShot($page, 'settings-refused-375-sv');
});

it('keeps the order and the focus when an older reading of the list comes late', function (): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/settings/categories'));
    // The first reading is done at the server, but its answer is held until the second move is saved.
    $page->script(<<<'JS'
        (() => {
            const { open } = XMLHttpRequest.prototype;
            window.saved = 0;
            XMLHttpRequest.prototype.open = function (method, url, ...rest) {
                this.addEventListener('load', (event) => {
                    if (method.toUpperCase() !== 'GET') {
                        window.saved++;
                    } else if (!window.late) {
                        event.stopImmediatePropagation();
                        window.late = () => this.dispatchEvent(new ProgressEvent('load'));
                    }
                });

                return open.call(this, method, url, ...rest);
            };
        })()
        JS);
    $names = "[...document.querySelectorAll('[data-testid=\"categories\"] [data-category]')].map((row) => row.dataset.category).join()";
    $up = "[data-move=\"{$this->categories['Abonnemang']}:-1\"]";

    $page->click($up);
    categoriesWait($page, 'window.saved === 1 && window.late');
    $page->click($up);
    categoriesWait($page, 'window.saved === 2');
    $page->wait(1);
    $page->script('window.late()');
    $page->wait(1);

    expect($page->script($names))->toBe('Boende,Mat,Transport,Abonnemang,Hälsa,Nöjen')
        ->and($page->script("document.activeElement === document.querySelector('{$up}')"))->toBeTrue()
        ->and($this->household->categories()->pluck('name')->all())->toBe(['Boende', 'Mat', 'Transport', 'Abonnemang', 'Hälsa', 'Nöjen']);
});

it('shows the household by category, and says that it is only what is shared', function (int $width, string $locale, string $scheme): void {
    categoriesMonths($this);
    categoriesColour($this);
    $this->home->expense(987600, description: 'Hemlig resa');
    $this->home->entry($this->sam, 60000, categoryId: $this->categories['Mat']);

    $sv = $locale === 'sv';
    categoriesSignIn($this, $this->sam, $locale);
    $page = categoriesPage(visit('/statistics?tab=categories'), $width, $scheme);
    categoriesWait($page, "document.querySelector('[data-testid=\"category-bars\"]') && document.querySelector('[data-testid=\"month-columns\"] svg')");
    $page->wait(1);
    categoriesShot($page, "panel-{$width}-{$locale}-{$scheme}");

    expect(categoriesText($page, '[data-testid="shared-only"]'))->toStartWith($sv ? 'Bara det ni delar' : 'Only what you share')
        ->and(categoriesText($page, '[data-testid="household-total"]'))->toContain($sv ? 'Totalt i december hittills' : 'Total in December so far')
        ->toContain($sv ? 'varav från sparande: 500,00 kr' : 'of which from savings: SEK 500.00')
        ->and(categoriesText($page, '[data-testid="household-amount"]'))->toBe($sv ? '19 600,00 kr' : 'SEK 19,600.00')
        ->and($page->script("[...document.querySelectorAll('[data-bar]')].map((bar) => bar.dataset.bar)"))->toBe([(string) $this->categories['Boende'], (string) $this->categories['Mat'], 'uncategorised'])
        ->and($page->script("document.querySelector('[data-testid=\"difference\"]')"))->toBeNull()
        ->and(categoriesText($page, '[data-testid="month-notes"]'))->toContain($sv ? 'Aldrig öppnade' : 'Never opened')
        ->and($page->script(CATEGORIES_FIT))->toBeTrue();

    $page->click("[data-bar=\"{$this->categories['Mat']}\"]");
    categoriesWait($page, "document.querySelector('[aria-pressed=\"true\"][data-bar]')");
    categoriesChoose($page, '#categories-month', $sv ? 'november 2026' : 'November 2026');
    expect(categoriesText($page, '[data-testid="difference"]'))->toContain($sv ? '800,00 kr mer än i oktober' : 'SEK 800.00 more than in October')
        ->and($page->script("document.querySelector('[data-testid=\"not-closed\"]')"))->toBeNull();
    $page->wait(1);
    categoriesShot($page, "panel-chosen-{$width}-{$locale}-{$scheme}");
    $page->assertNoSmoke();
})->with([[375, 'sv', 'light'], [375, 'en', 'dark'], [1280, 'sv', 'light'], [1280, 'en', 'dark']]);

it('marks a month where a cost has no figure, and compares it with none', function (int $width): void {
    categoriesColour($this);

    foreach (['2026-10', '2026-11'] as $month) {
        StatisticsFixtures::month($this->household, $month, [
            ['name' => 'Avgift', 'group' => 'Boende', 'base' => 1200000, 'item' => $this->cost],
            ['name' => 'Målning', 'group' => 'Övrigt', 'base' => 250000],
        ], ['open' => true]);
    }

    CostMonthLine::query()->where('item_name', 'Målning')->whereHas('month', fn (Builder $month) => $month->where('month', '2026-10-01'))->sole()->update(['base_minor' => null]);
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/statistics?tab=categories'), $width);
    categoriesWait($page, "document.querySelector('[data-testid=\"household-total\"]')");

    // November is whole, but the month before it is not.
    expect(categoriesText($page, '[data-testid="household-total"]'))->toContain('Totalt i november')
        ->and($page->script("document.querySelector('[data-testid=\"difference\"]')"))->toBeNull()
        ->and($page->script("document.querySelector('[data-testid=\"incomplete\"]')"))->toBeNull()
        ->and(categoriesText($page, '[data-testid="month-notes"]'))->toBe('Saknar siffra för någon kostnad: okt. 2026');

    categoriesChoose($page, '#categories-month', 'oktober 2026');
    expect(categoriesText($page, '[data-testid="incomplete"]'))->toContain('räknas som noll')
        ->and($page->script(CATEGORIES_FIT))->toBeTrue();
    $page->wait(1);
    categoriesShot($page, "panel-incomplete-{$width}-sv");
})->with([375, 1280]);

it('says where to begin when no month is opened', function (): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/statistics?tab=categories'));
    categoriesWait($page, "document.querySelector('[data-testid=\"statistics-empty\"]')");
    expect($page->script("document.querySelector('[data-testid=\"statistics-empty\"]').dataset.reason"))->toBe('opened-months')
        ->and($page->script("document.querySelector('[data-testid=\"range-form\"]') !== null"))->toBeTrue();
});

it('gives an expense in the ledger a category, and sends none that was not touched', function (int $width): void {
    $entry = $this->home->entry($this->sam, categoryId: $this->categories['Mat']);
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/ledger'), $width);
    categoriesWatch($page);
    expect(categoriesText($page, '[data-testid="entry-category"]'))->toBe('Kategori: Mat');

    $page->click('[data-testid="edit-entry"]');
    categoriesWait($page, "document.querySelector('#entry-category')");
    $page->click('[data-testid="save-entry"]');
    categoriesWait($page, "!document.querySelector('[role=\"dialog\"]')");
    expect($page->script("'category_id' in window.sent[0]"))->toBeFalse()
        ->and($entry->refresh()->category_id)->toBe($this->categories['Mat']);

    $page->click('[data-testid="edit-entry"]');
    categoriesWait($page, "document.querySelector('#entry-category')");
    categoriesChoose($page, '#entry-category', 'Nöjen');
    categoriesShot($page, "entry-{$width}-sv");
    // What a debt is, and what it is not.
    categoriesChoose($page, '#entry-kind', 'Skuld');
    expect($page->script("document.querySelector('#entry-category')"))->toBeNull()
        ->and(categoriesText($page, '[role="dialog"]'))->toContain('Pengar som någon lämnade över')->toContain('välj Utgift i stället');
    categoriesShot($page, "entry-debt-{$width}-sv");
    categoriesChoose($page, '#entry-kind', 'Utgift');
    $page->click('[data-testid="save-entry"]');
    categoriesWait($page, "document.querySelector('[data-testid=\"entry-category\"]').innerText.includes('Nöjen')");
    expect(LedgerEntry::query()->sole()->category_id)->toBe($this->categories['Nöjen']);
})->with([375, 1280]);

it('gives a new cost and a one-off line a category', function (): void {
    categoriesMonths($this);
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/costs'));
    categoriesWatch($page);
    expect(categoriesText($page, '[data-testid="item-category"]'))->toBe('Utan kategori');

    foreach (['Bredband' => null, 'Hyra' => 'Boende'] as $name => $category) {
        $page->click('[data-testid="add-item"]');
        categoriesWait($page, "document.querySelector('#item-name')");
        $page->type('#item-name', $name)->type('#item-amount', '300');

        if ($category !== null) {
            categoriesChoose($page, '#item-category', $category);
            categoriesShot($page, 'cost-375-sv');
        }

        $page->click('[data-testid="save-item"]');
        categoriesWait($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-item=\"{$name}\"]')");
    }

    expect($page->script("window.sent.map((body) => 'category_id' in body)"))->toBe([false, true])
        ->and(CostItem::query()->where('name', 'Hyra')->sole()->category_id)->toBe($this->categories['Boende'])
        ->and($page->script(CATEGORIES_FIT))->toBeTrue();
    categoriesShot($page, 'costs-375-sv');

    $page->navigate('/months/2026-12');
    $page->script(pageRenderedScript());
    categoriesWatch($page);

    foreach (['Städning' => null, 'Lampa' => 'Boende'] as $name => $category) {
        $page->click('[data-testid="add-one-off"]');
        categoriesWait($page, "document.querySelector('#one-off-name')");
        $page->type('#one-off-name', $name)->type('#one-off-amount', '400');
        categoriesChoose($page, '#one-off-group', $this->cost->group->name);

        if ($category !== null) {
            categoriesChoose($page, '#one-off-category', $category);
        }

        $page->click('[role="dialog"] button[type="submit"]');
        categoriesWait($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-line=\"{$name}\"]')");
    }

    expect($page->script("window.sent.map((body) => 'category_id' in body)"))->toBe([false, true])
        ->and(CostMonthLine::query()->where('item_name', 'Lampa')->sole()->category_id)->toBe($this->categories['Boende']);
    $page->script('window.sent.length = 0');
    $page->click('[data-line="Målning"] [data-testid="edit-line"]');
    categoriesWait($page, "document.querySelector('#line-category')");
    categoriesChoose($page, '#line-category', 'Boende');
    categoriesShot($page, 'line-375-sv');
    $page->click('[data-testid="save-line"]');
    categoriesWait($page, "!document.querySelector('[role=\"dialog\"]')");
    // A line of a recurring cost goes by the cost.
    $page->click('[data-line="Avgift"] [data-testid="edit-line"]');
    categoriesWait($page, "document.querySelector('#line-note')");
    expect($page->script("document.querySelector('#line-category')"))->toBeNull()
        ->and($page->script('window.sent'))->toBe([['category_id' => $this->categories['Boende']]]);
});

it('says that what is on the bill of a card must not be entered twice', function (string $path, string $button, string $words): void {
    $card = $this->home->card();
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit(str_replace('{card}', $card->id, $path)));
    $page->click($button);
    categoriesWait($page, "document.querySelector('[role=\"dialog\"] [data-testid=\"card-bill\"]')");
    $page->script("document.querySelector('[data-testid=\"card-bill\"]').scrollIntoView({ block: 'center' })");
    categoriesShot($page, 'card-bill-'.str_replace(' ', '-', $words).'-375-sv');
    expect(categoriesText($page, '[data-testid="card-bill"]'))->toContain($words)->toContain('räknas det två gånger');
})->with([
    ['/personal/payments', '[data-testid="add-payment"]', 'Mina skulder'],
    ['/personal/debts/{card}', '[data-testid="edit-debt"]', 'Mina betalningar'],
]);

/** Asks for a new category in a field, and waits for where its name goes. */
function categoriesAskForNew(mixed $page, string $field): void
{
    categoriesChoose($page, $field, 'Ny kategori…');
    categoriesWait($page, "document.activeElement?.matches('{$field}-new')");
}

/** Opens the form for an expense with something in it. */
function categoriesNewExpense(mixed $page): void
{
    $page->click('[data-testid="add-expense"]');
    categoriesWait($page, "document.querySelector('#expense-amount')");
    $page->type('#expense-amount', '249,50')->type('#expense-what', 'Tulpanlökar');
}

const CATEGORIES_EXPENSE_FILLED_IN = '[document.querySelector("#expense-amount").value, document.querySelector("#expense-what").value]';

it('adds a category from the form for an expense, and keeps what is filled in', function (int $width, string $scheme): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/expenses'), $width, $scheme);
    categoriesWatch($page);
    categoriesNewExpense($page);
    categoriesAskForNew($page, '#expense-category');
    $page->type('#expense-category-new', 'Trädgård');
    categoriesShot($page, "new-{$width}-sv");
    $dialog = $page->script('(({ scrollWidth, clientWidth }) => scrollWidth <= clientWidth)(document.querySelector("[role=dialog]"))');
    expect($dialog)->toBeTrue()
        ->and($page->script(CATEGORIES_FIT))->toBeTrue();

    $page->click('[data-testid="add-new-category"]');
    categoriesWait($page, "document.querySelector('#expense-category').innerText.trim() === 'Trädgård'");
    $made = $this->household->categories()->where('name', 'Trädgård')->sole();
    expect($page->script('window.changed'))->toBe(['/api/v1/categories'])
        ->and($page->script(CATEGORIES_EXPENSE_FILLED_IN))->toBe(['249,50', 'Tulpanlökar'])
        ->and($page->script('document.activeElement.id'))->toBe('expense-category')
        ->and($page->script("document.querySelector('#expense-category-new')"))->toBeNull();

    $page->click('[data-testid="save-expense"]');
    categoriesWait($page, "!document.querySelector('[role=\"dialog\"]') && document.querySelector('[data-bar=\"{$made->id}\"]')");
    expect(PersonalExpense::query()->sole()->category_id)->toBe($made->id);
    $page->assertNoSmoke();
})->with([[375, 'light'], [375, 'dark'], [1280, 'light']]);

it('chooses the category there is when the name is in use, also when somebody has just added it', function (): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/expenses'));
    categoriesWatch($page);
    categoriesNewExpense($page);
    categoriesAskForNew($page, '#expense-category');
    $page->type('#expense-category-new', 'hÄLSA')->click('[data-testid="add-new-category"]');
    categoriesWait($page, "document.querySelector('#expense-category').innerText.trim() === 'Hälsa'");
    expect($page->script('window.changed'))->toBe([]);

    Category::factory()->for($this->household)->create(['name' => 'Resor', 'sort_order' => 7]);
    categoriesAskForNew($page, '#expense-category');
    $page->type('#expense-category-new', 'resor')->click('[data-testid="add-new-category"]');
    categoriesWait($page, "document.querySelector('#expense-category').innerText.trim() === 'Resor'");
    expect($page->script(CATEGORIES_EXPENSE_FILLED_IN))->toBe(['249,50', 'Tulpanlökar'])
        ->and($this->household->categories()->count())->toBe(7);
});

it('brings a removed category back where one is chosen', function (): void {
    resolve(CategoryEditor::class)->remove(Category::query()->findOrFail($this->categories['Transport']));
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/expenses'));
    categoriesNewExpense($page);
    categoriesAskForNew($page, '#expense-category');
    $page->type('#expense-category-new', 'transport')->click('[data-testid="add-new-category"]');
    categoriesWait($page, "document.querySelector('#expense-category').innerText.trim() === 'Transport'");
    expect(Category::query()->findOrFail($this->categories['Transport'])->removed_at)->toBeNull()
        ->and($this->household->categories()->count())->toBe(6);
});

it('does not offer a contributor to add a category', function (): void {
    categoriesSignIn($this, $this->kim);
    $page = categoriesPage(visit('/personal/expenses'));
    categoriesNewExpense($page);
    $page->click('#expense-category');
    categoriesWait($page, "document.querySelector('[role=\"option\"]')");
    expect($page->script("[...document.querySelectorAll('[role=\"option\"]')].map((option) => option.innerText.trim())"))
        ->toBe(['Utan kategori', 'Boende', 'Mat', 'Transport', 'Hälsa', 'Nöjen', 'Abonnemang']);
});

it('says why a category was not added, and loses nothing that was typed', function (int $width): void {
    Category::factory()->for($this->household)->count(44)->sequence(fn ($sequence): array => ['name' => 'Kategori '.$sequence->index, 'sort_order' => 100 + $sequence->index])->create();
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/expenses'), $width);
    categoriesWatch($page);
    categoriesNewExpense($page);
    categoriesAskForNew($page, '#expense-category');
    $page->type('#expense-category-new', 'Trädgård')->click('[data-testid="add-new-category"]');
    categoriesWait($page, "document.querySelector('[data-testid=\"new-category\"] [data-testid=\"api-action-alert\"]')");
    expect(categoriesText($page, '[data-testid="new-category"]'))->toContain('högst 50')
        ->and($page->script("document.querySelector('#expense-category-new').value"))->toBe('Trädgård')
        ->and($page->script(CATEGORIES_EXPENSE_FILLED_IN))->toBe(['249,50', 'Tulpanlökar'])
        ->and($page->script(CATEGORIES_FIT))->toBeTrue();
    categoriesShot($page, "new-refused-{$width}-sv");

    // There is room again, but the answer is lost: the next try finds what was made.
    resolve(CategoryEditor::class)->remove(Category::query()->findOrFail($this->categories['Transport']));
    $page->script("window.whatToDo = 'lose'");
    $page->click('[data-testid="add-new-category"]');
    categoriesWait($page, "document.querySelector('[data-testid=\"new-category\"]').innerText.includes('Något gick fel')");
    expect($page->script("document.querySelector('#expense-category-new').value"))->toBe('Trädgård');

    $page->script("window.whatToDo = ''");
    $page->click('[data-testid="add-new-category"]');
    categoriesWait($page, "document.querySelector('#expense-category').innerText.trim() === 'Trädgård'");
    expect($page->script(CATEGORIES_EXPENSE_FILLED_IN))->toBe(['249,50', 'Tulpanlökar'])
        ->and($this->household->categories()->where('name', 'Trädgård')->count())->toBe(1);
})->with([375, 1280]);

it('adds a category with the keyboard alone, and Escape closes no more than the name', function (): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/expenses'), 1280);
    categoriesWatch($page);
    categoriesNewExpense($page);

    $ask = function () use ($page): void {
        $page->keys('#expense-category', 'Enter');
        categoriesWait($page, "document.activeElement?.role === 'option'");
        $page->keys('[role="option"]:focus', 'End');
        categoriesWait($page, "document.activeElement?.innerText.trim() === 'Ny kategori…'");
        $page->keys('[role="option"]:focus', 'Enter');
        categoriesWait($page, "document.activeElement?.id === 'expense-category-new'");
    };

    $ask();
    $page->keys('#expense-category-new', 'Escape');
    categoriesWait($page, "document.activeElement?.id === 'expense-category'");
    expect($page->script("document.querySelector('#expense-category-new')"))->toBeNull()
        ->and($page->script(CATEGORIES_EXPENSE_FILLED_IN))->toBe(['249,50', 'Tulpanlökar']);

    $ask();
    $page->type('#expense-category-new', 'Trädgård')->keys('#expense-category-new', 'Enter');
    categoriesWait($page, "document.activeElement?.id === 'expense-category' && document.activeElement.innerText.trim() === 'Trädgård'");
    // Enter was for the category alone.
    expect($page->script('window.changed'))->toBe(['/api/v1/categories'])
        ->and(PersonalExpense::query()->count())->toBe(0)
        ->and($page->script(CATEGORIES_EXPENSE_FILLED_IN))->toBe(['249,50', 'Tulpanlökar']);
});

it('does not save an expense while the name of a category is typed that is not added', function (string $button): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/expenses'));
    categoriesWatch($page);
    categoriesNewExpense($page);
    categoriesAskForNew($page, '#expense-category');
    $page->type('#expense-category-new', 'Trädgård')->click("[data-testid=\"{$button}\"]");
    categoriesWait($page, "document.activeElement?.id === 'expense-category-new'");
    $page->wait(1);
    expect($page->script('window.changed'))->toBe([])
        ->and($page->script(CATEGORIES_EXPENSE_FILLED_IN))->toBe(['249,50', 'Tulpanlökar']);
})->with(['save-expense', 'save-and-more']);

it('keeps a category that was added when the form is given up', function (): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/expenses'));
    categoriesNewExpense($page);
    categoriesAskForNew($page, '#expense-category');
    $page->type('#expense-category-new', 'Trädgård')->click('[data-testid="add-new-category"]');
    categoriesWait($page, "document.querySelector('#expense-category').innerText.trim() === 'Trädgård'");
    $page->keys('#expense-what', 'Escape');
    categoriesWait($page, "!document.querySelector('[role=\"dialog\"]')");

    categoriesNewExpense($page);
    categoriesChoose($page, '#expense-category', 'Trädgård');
    expect(categoriesText($page, '#expense-category'))->toBe('Trädgård')
        ->and(PersonalExpense::query()->count())->toBe(0);
});

it('adds a category in every other place where one is chosen', function (string $path, string $open, string $field, ?string $filled): void {
    categoriesMonths($this);
    $this->home->open();
    $this->home->entry($this->sam);

    $debt = $this->sam->personalDebts()->sole();
    $this->actingAs($this->sam)->postJson('/api/v1/me/personal/months/2026-12/lines', ['name' => 'Present', 'direction' => 'out', 'amount_minor' => 45000, 'currency' => 'SEK'])->assertCreated();
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit(str_replace('{debt}', (string) $debt->id, $path)));
    $page->click($open);

    if ($path === '/personal/debts') {
        $page->click('[data-testid="kind-instalment"]');
    }

    categoriesWait($page, "document.querySelector('{$field}')");

    if ($filled !== null) {
        $page->type($filled, 'Tulpaner');
    }

    categoriesAskForNew($page, $field);
    $page->type("{$field}-new", 'Trädgård');
    $page->keys("{$field}-new", 'Enter');
    categoriesWait($page, "document.querySelector('{$field}').innerText.trim() === 'Trädgård'");
    expect($this->household->categories()->where('name', 'Trädgård')->count())->toBe(1)
        ->and($page->script("document.querySelector('[role=\"dialog\"]') !== null"))->toBeTrue()
        ->and($page->script(CATEGORIES_FIT))->toBeTrue();

    if ($filled !== null) {
        expect($page->script("document.querySelector('{$filled}').value"))->toBe('Tulpaner');
    }

    $page->assertNoSmoke();
})->with([
    'a payment' => ['/personal/payments', '[data-testid="add-payment"]', '#payment-category', '#payment-name'],
    'a new debt' => ['/personal/debts', '[data-testid="add-debt"]', '#debt-category', '#debt-name'],
    'a debt' => ['/personal/debts/{debt}', '[data-testid="edit-debt"]', '#debt-category', '#debt-name'],
    'a line of my month' => ['/personal/months', '[data-line="Present"] [data-testid="edit-line"]', '#personal-line-category', null],
    'a cost' => ['/costs', '[data-testid="add-item"]', '#item-category', '#item-name'],
    'an entry of the ledger' => ['/ledger', '[data-testid="edit-entry"]', '#entry-category', null],
    'a one-off line' => ['/months/2026-12', '[data-testid="add-one-off"]', '#one-off-category', '#one-off-name'],
    'a line of a month' => ['/months/2026-12', '[data-line="Målning"] [data-testid="edit-line"]', '#line-category', null],
]);

it('adds a category in the row of what it is chosen for, and saves it there', function (int $width): void {
    categoriesSignIn($this, $this->sam);
    $page = categoriesPage(visit('/personal/categories'), $width);
    $field = '#'.$page->script("document.querySelector('[data-row=\"Gym\"] button').id");
    categoriesAskForNew($page, $field);
    $page->type("{$field}-new", 'Träning');
    categoriesShot($page, "new-row-{$width}-sv");
    expect($page->script(CATEGORIES_FIT))->toBeTrue();
    $page->keys("{$field}-new", 'Enter');
    expect(categoriesTold($page, 'Gym', 'saved'))->toBe('Sparat: Träning')
        ->and($this->gym->refresh()->category_id)->toBe($this->household->categories()->where('name', 'Träning')->sole()->id);

    // The other rows have it too.
    categoriesChoose($page, '[data-row="Tidning"] button', 'Träning');
    expect(categoriesTold($page, 'Tidning', 'saved'))->toBe('Sparat: Träning');
})->with([375, 1280]);
