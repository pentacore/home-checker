<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\CostMonthMember;
use App\Households\Household;
use App\Models\User;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgageActual;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Utilities\UtilityReading;
use Tests\Support\StatisticsFixtures;

/*
 * The statistics page on a phone: nothing may push the page wider than the window (the tables scroll inside their own
 * boxes), the tabs and the range work in the browser, a month whose transfer was set by hand is flagged, and a change
 * is told by arrows and signs. Every assertion reads the text the page has drawn (innerText), never the Inertia payload.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    // The browser reaches the app on a random local port; Sanctum treats a request as first party by host and port.
    config()->set('sanctum.stateful', ['127.0.0.1:*']);

    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->member = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    User::factory()->inHousehold($this->household)->create(['name' => 'Alex With A Remarkably Long Name That Should Wrap']);
    $this->household->update(['payer_id' => $this->member->id]);

    $power = CostItem::factory()->for($this->household)->for(CostGroup::factory()->for($this->household)->create(['name' => 'Boende']), 'group')->electricity()->create(['name' => 'El']);

    // Fourteen closed months (2025-10 to 2026-11) over eight cost groups, so the stacked bars have to fold some of them. The
    // rent rises after May 2026, a streaming service ends after May 2026 and a dog insurance starts in October 2026.
    $groups = ['Boende', 'Mat', 'Resor', 'Nöje', 'Hälsa', 'Hund', 'Barn', 'Övrigt med ett mycket långt gruppnamn som måste radbrytas'];

    foreach (range(0, 13) as $step) {
        $month = sprintf('%04d-%02d', 2025 + intdiv(9 + $step, 12), (9 + $step) % 12 + 1);
        $lines = [];

        foreach ($groups as $position => $group) {
            $lines[] = ['name' => $position === 0 ? 'Avgift' : 'Post '.($position + 1), 'group' => $group, 'base' => (8 - $position) * 100000 + ($position === 0 && $month > '2026-05' ? 100000 : 0), 'partner' => (8 - $position) * 30000];
        }

        $lines[] = ['name' => 'El', 'group' => 'Boende', 'base' => 120000 + $step * 1000, 'partner' => 40000, 'item' => $power];

        if ($month <= '2026-05') {
            $lines[] = ['name' => 'Netflix', 'group' => 'Nöje', 'base' => 17900, 'partner' => 8000];
        }

        if ($month >= '2026-10') {
            $lines[] = ['name' => 'Hundförsäkring', 'group' => 'Hund', 'base' => 45000, 'partner' => 20000];
        }

        // September 2026: the transfer was agreed by hand and not calculated.
        StatisticsFixtures::month($this->household, $month, $lines, $month === '2026-09'
            ? ['override_minor' => 900000, 'override_reason' => 'Alex paid the deposit']
            : []);

        UtilityReading::factory()->for($power, 'item')->create(['month' => $month.'-01']);
    }

    // The mortgage: the bank reported the months up to October, the rest is projected.
    $mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);
    $mortgage->ensureBaseline();

    $part = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['name' => 'Rörligt', 'opening_month' => '2026-01-01', 'opening_balance_minor' => 100000000]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-01-01', 'rate' => '4.0000', 'monthly_amortisation_minor' => 100000]);

    foreach (range(1, 10) as $number) {
        MortgageActual::factory()->for($part, 'part')->create(['month' => sprintf('2026-%02d-01', $number), 'interest_minor' => 330000 - $number * 300, 'amortisation_minor' => 100000]);
    }

    $this->actingAs($this->member);
});

/** The condition under which a tab has drawn its figures. */
const STATISTICS_READY = [
    'overview' => "document.querySelector('[data-testid=\"overview-table\"] tbody tr')",
    'categories' => "document.querySelector('[data-testid=\"category-bars\"] li') && document.querySelector('[data-testid=\"month-columns\"] svg')",
    'items' => "document.querySelector('[data-testid=\"items-table\"] tbody tr')",
    'changes' => "document.querySelector('[data-testid=\"changes-table\"] tbody tr')",
    'year-over-year' => "document.querySelector('[data-testid=\"year-table\"] tbody tr')",
    'utilities' => "document.querySelector('[data-testid^=\"utility-table-\"] tbody tr')",
    'interest' => "document.querySelector('[data-testid=\"interest-table\"] tbody tr')",
];

it('fits every statistics tab inside a phone screen', function (string $tab): void {
    $page = visit('/statistics?tab='.$tab.($tab === 'changes' ? '&since=2025-10' : ''))->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY[$tab]));

    $page->assertScript('window.innerWidth', 375)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        // The wide tables scroll inside their own boxes, the tabs too: nothing pushes the page sideways.
        ->assertScript("(() => { const box = document.querySelector('[data-testid=\"statistics-tabs\"]'); return box.scrollWidth > box.clientWidth && getComputedStyle(box).overflowX === 'auto'; })()")
        ->assertScript("[...document.querySelectorAll('main table')].every((table) => { const box = table.parentElement; return getComputedStyle(box).overflowX === 'auto' || box.scrollWidth <= box.clientWidth; })");
})->with(['overview', 'categories', 'items', 'changes', 'year-over-year', 'utilities', 'interest']);

it('shows the usage of a utility paid the month after in the month it was used', function (): void {
    CostItem::query()->where('name', 'El')->sole()->update(['paid_month_after' => true]);

    $page = visit('/statistics?tab=utilities&from=2026-10&to=2026-11')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['utilities']));

    // October's and November's amounts, and the usage of September and October that they are for.
    $page->assertScript("[...document.querySelectorAll('[data-testid^=\"utility-table-\"] tbody tr')].map((row) => [row.dataset.month, ...[...row.querySelectorAll('td')].map((cell) => cell.innerText === '–' ? 'no' : 'yes')].join(' '))", [
        '2026-09 yes no no',
        '2026-10 yes yes yes',
        '2026-11 no yes yes',
    ])
        ->assertScript("[...document.querySelectorAll('[data-testid^=\"utility-table-\"] thead th')].map((cell) => cell.innerText.trim())", ['Month', 'kWh (used)', 'Reading total (paid)', 'Closed amount (paid)'])
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});

it('draws the stacked bars, folds the smallest groups and keeps the numbers beneath', function (): void {
    $page = visit('/statistics')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['overview']));

    $page->assertScript("document.querySelectorAll('[data-testid=\"stacked-bar-canvas\"] svg path').length > 0")
        ->assertScript("document.querySelector('[data-testid=\"stacked-bar-canvas\"]').getAttribute('role') === 'img' && document.querySelector('[data-testid=\"stacked-bar-canvas\"]').getAttribute('aria-label').includes('December 2025')")
        // Eight groups: six entries in the legend, the last naming the three folded into it; every group still in the totals table.
        ->assertScript("document.querySelectorAll('[data-testid=\"stacked-bar-legend\"] li').length === 6")
        ->assertScript("document.querySelector('[data-testid=\"stacked-bar-other\"]').innerText.startsWith('Other groups: ')")
        ->assertScript("document.querySelectorAll('[data-testid=\"group-totals\"] tbody tr').length === 8")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});

it('switches tabs in the browser and Back goes back', function (): void {
    $page = visit('/statistics')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['overview']));

    $page->assertScript("document.querySelector('[data-tab=\"overview\"]').getAttribute('data-state') === 'active'")
        ->assertScript("document.querySelector('[role=\"tablist\"]') !== null && document.querySelectorAll('[role=\"tab\"]').length === 7 && document.querySelector('[role=\"tabpanel\"]') !== null");

    $page->click('[data-tab="items"]');
    $page->script(waitUntilScript(STATISTICS_READY['items']));

    // The rendered table is the items' and the overview's is gone; the address carries the tab.
    $page->assertScript("window.location.search === '?tab=items'")
        ->assertScript("document.querySelector('[data-tab=\"items\"]').getAttribute('data-state') === 'active'")
        ->assertScript("document.querySelector('[data-testid=\"overview-table\"]') === null")
        ->assertScript("document.querySelector('[data-testid=\"items-table\"]').innerText.includes('Hundförsäkring')")
        ->assertScript("document.querySelector('[data-testid=\"items-count\"]').innerText.includes('items')");

    $page->script('window.history.back()');
    $page->script(waitUntilScript(STATISTICS_READY['overview']));

    $page->assertScript("window.location.search === ''")
        ->assertScript("document.querySelector('[data-tab=\"overview\"]').getAttribute('data-state') === 'active'")
        ->assertScript("document.querySelector('[data-testid=\"items-table\"]') === null");
});

it('moves between the tabs with the keyboard', function (): void {
    $page = visit('/statistics')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['overview']));

    // Arrow keys move the focus, Enter picks the tab: a tab is not visited on every key press.
    $page->script("document.querySelector('[data-tab=\"overview\"]').focus()");
    $page->keys('[data-tab="overview"]', 'ArrowRight');
    $page->assertScript("document.activeElement.getAttribute('data-tab') === 'categories'");
    $page->keys('[data-tab="categories"]', 'ArrowRight');
    $page->assertScript("document.activeElement.getAttribute('data-tab') === 'items'");
    $page->keys('[data-tab="items"]', 'Enter');
    $page->script(waitUntilScript(STATISTICS_READY['items']));

    $page->assertScript("window.location.search === '?tab=items'");
});

it('changes the range and the since month in the browser', function (): void {
    $page = visit('/statistics')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['overview']));

    // The 12 latest closed months by default.
    $page->assertScript("document.querySelectorAll('[data-testid=\"overview-table\"] tbody tr').length === 12")
        ->assertScript("document.querySelector('#statistics-from').value === '2025-12' && document.querySelector('#statistics-to').value === '2026-11'");

    $page->type('#statistics-from', '2026-08')->click('[data-testid="apply-range"]');
    $page->script(waitUntilScript("document.querySelectorAll('[data-testid=\"overview-table\"] tbody tr').length === 4"));

    $page->assertScript("window.location.search === '?from=2026-08&to=2026-11'")
        ->assertScript("document.querySelector('[data-testid=\"overview-table\"] tbody tr').dataset.month === '2026-08'")
        ->assertScript("document.querySelector('[data-testid=\"overview-totals\"]').innerText.includes('All 4 months')")
        ->assertScript("document.querySelector('#statistics-from').value === '2026-08'");

    // The range travels to the next tab, and back to the default on request.
    $page->click('[data-tab="utilities"]');
    $page->script(waitUntilScript(STATISTICS_READY['utilities']));
    $page->assertScript("window.location.search === '?from=2026-08&tab=utilities&to=2026-11'")
        ->assertScript("document.querySelectorAll('[data-testid^=\"utility-table-\"] tbody tr').length === 4");

    $page->click('[data-testid="reset-range"]');
    $page->script(waitUntilScript("document.querySelectorAll('[data-testid^=\"utility-table-\"] tbody tr').length === 12"));
    $page->assertScript("window.location.search === '?tab=utilities'");

    // A range that runs backwards is refused in the form, before any request.
    $page->script("(() => { const set = (id, value) => { const input = document.getElementById(id); Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, value); input.dispatchEvent(new Event('input', { bubbles: true })); }; set('statistics-from', '2026-10'); set('statistics-to', '2026-02'); })()");
    $page->click('[data-testid="apply-range"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"range-form\"]').innerText.includes('The last month must not be before the first month.')"));

    $page->assertScript("window.location.search === '?tab=utilities'");

    // The month to compare with is picked from the closed months.
    $page->click('[data-tab="changes"]');
    $page->script(waitUntilScript(STATISTICS_READY['changes']));
    $page->click('#statistics-since');
    $page->script(waitUntilScript("document.querySelectorAll('[role=\"option\"]').length === 14"));
    $page->click('[role="option"]:has-text("May 2026")');
    $page->script(waitUntilScript("window.location.search === '?since=2026-05&tab=changes'"));
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"changes-summary\"]').innerText.includes('May 2026')"));

    $page->assertScript("document.querySelector('[data-testid=\"changes-panel\"]').innerText.includes('Each item in May 2026 against the same item in November 2026')");

    // The year is picked too.
    $page->click('[data-tab="year-over-year"]');
    $page->script(waitUntilScript(STATISTICS_READY['year-over-year']));
    $page->assertScript("document.querySelector('[data-testid=\"months-compared\"]').innerText.includes('2026 against 2025: 2 months')");
});

/**
 * A script that makes the browser send every deferred-figures request (a partial reload, `X-Inertia-Partial-Data`) for an
 * address holding `$needle` only after `$delayMs`, and nothing at all if it was aborted in the meantime: a slow answer, on
 * purpose, so that a stale one could arrive after a newer one. The visit itself (the page without its figures) is not
 * delayed. It keeps `window.__held` (the requests held back), `window.__fired` (each when its time came, and whether it had
 * been aborted: an unsent request keeps its ready state after `abort()`, so the abort is recorded) and `window.__loaded`
 * (the answers that came).
 */
function delayDeferredRequestsScript(string $needle, int $delayMs): string
{
    $needle = json_encode($needle, JSON_THROW_ON_ERROR);

    return <<<JS
        (() => {
            const open = XMLHttpRequest.prototype.open;
            const send = XMLHttpRequest.prototype.send;
            const setHeader = XMLHttpRequest.prototype.setRequestHeader;
            const abort = XMLHttpRequest.prototype.abort;
            XMLHttpRequest.prototype.abort = function () {
                this.__aborted = true;
                return abort.call(this);
            };
            XMLHttpRequest.prototype.open = function (method, url, ...rest) {
                this.__url = String(url);
                this.__partial = false;
                return open.call(this, method, url, ...rest);
            };
            XMLHttpRequest.prototype.setRequestHeader = function (name, value) {
                if (name.toLowerCase() === 'x-inertia-partial-data') {
                    this.__partial = true;
                }
                return setHeader.call(this, name, value);
            };
            XMLHttpRequest.prototype.send = function (...args) {
                if (!this.__partial || !this.__url.includes({$needle})) {
                    return send.apply(this, args);
                }
                window.__held = (window.__held || []).concat([this.__url]);
                this.addEventListener('load', () => { window.__loaded = (window.__loaded || []).concat([this.__url]); });
                setTimeout(() => {
                    window.__fired = (window.__fired || []).concat([this.__url + ' aborted=' + !!this.__aborted]);
                    if (!this.__aborted) {
                        send.apply(this, args);
                    }
                }, {$delayMs});
            };
        })()
    JS;
}

/** A script that sets a field the way typing does, so that the app sees it. */
function setFieldScript(string $id, string $value): string
{
    return "(() => { const input = document.getElementById('{$id}'); Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, '{$value}'); input.dispatchEvent(new Event('input', { bubbles: true })); })()";
}

it('keeps the last range asked for when it is changed twice in a row, though the first answer is slow', function (): void {
    $page = visit('/statistics')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['overview']));

    // The answer to the first range takes 1.5 s; the second range is asked for at once. The first answer must not land after it.
    $page->script(delayDeferredRequestsScript('from=2026-01', 1500));
    $page->script(setFieldScript('statistics-from', '2026-01'));
    $page->script("document.querySelector('[data-testid=\"apply-range\"]').click()");
    // The first visit has landed and its figures are on their way (held back) before the second range is asked for.
    $page->script(waitUntilScript("window.location.search === '?from=2026-01&to=2026-11'"));
    $page->script('new Promise((resolve) => setTimeout(resolve, 300))');
    $page->script(setFieldScript('statistics-from', '2026-09'));
    $page->script("document.querySelector('[data-testid=\"apply-range\"]').click()");
    $page->script(waitUntilScript("document.querySelectorAll('[data-testid=\"overview-table\"] tbody tr').length === 3"));
    $page->script('new Promise((resolve) => setTimeout(resolve, 2200))');

    // The figures of the first range were held back, and were taken back (aborted) before they could be sent.
    $page->assertScript("(window.__held || []).length === 1 && window.__fired[0].endsWith('aborted=true') && (window.__loaded || []).length === 0")
        ->assertScript("document.querySelectorAll('[data-testid=\"overview-table\"] tbody tr').length === 3")
        ->assertScript("window.location.search === '?from=2026-09&to=2026-11'")
        ->assertScript("document.querySelector('#statistics-from').value === '2026-09'");
});

it('does not let the figures of the range the person left land on the page they went to through the sidebar', function (): void {
    $page = visit('/statistics')->on()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['overview']));

    // A slow answer for a range, and before it comes the person follows the sidebar link to the statistics without a range.
    $page->script(delayDeferredRequestsScript('from=2026-09', 1500));
    $page->script(setFieldScript('statistics-from', '2026-09'));
    $page->script("document.querySelector('[data-testid=\"apply-range\"]').click()");
    $page->script(waitUntilScript("window.location.search === '?from=2026-09&to=2026-11'"));
    $page->script('new Promise((resolve) => setTimeout(resolve, 300))');
    $page->script("[...document.querySelectorAll('a')].find((link) => new URL(link.href).pathname === '/statistics' && new URL(link.href).search === '').click()");
    $page->script(waitUntilScript("window.location.search === '' && document.querySelectorAll('[data-testid=\"overview-table\"] tbody tr').length === 12"));
    $page->script('new Promise((resolve) => setTimeout(resolve, 2200))');

    // The figures of the range that was left were held back and taken back before they could be sent; the default page is
    // still the default page: twelve months and the default range in the fields.
    $page->assertScript("(window.__held || []).length === 1 && window.__fired[0].endsWith('aborted=true') && (window.__loaded || []).length === 0")
        ->assertScript("document.querySelectorAll('[data-testid=\"overview-table\"] tbody tr').length === 12")
        ->assertScript("document.querySelector('#statistics-from').value === '2025-12' && document.querySelector('#statistics-to').value === '2026-11'");
});

it('shows the range the server fell back to in the fields and says so', function (): void {
    $page = visit('/statistics')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['overview']));

    // 323 months is more than the 240 the statistics read: the server drops the range and lands on the default page, whose
    // range is the very one that was there before, so no prop changes.
    $page->script(setFieldScript('statistics-from', '2000-01'));
    $page->click('[data-testid="apply-range"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"range-fallback\"]')?.innerText === 'The range you asked for could not be used, so another range is shown.'"));

    $page->assertScript("document.querySelector('#statistics-from').value === '2025-12' && document.querySelector('#statistics-to').value === '2026-11'")
        ->assertScript("window.location.search === ''");

    // A range that is taken carries no such message.
    $page->script(setFieldScript('statistics-from', '2026-09'));
    $page->click('[data-testid="apply-range"]');
    $page->script(waitUntilScript("document.querySelectorAll('[data-testid=\"overview-table\"] tbody tr').length === 3"));

    $page->assertScript("document.querySelector('[data-testid=\"range-fallback\"]') === null")
        ->assertScript("document.querySelector('#statistics-from').value === '2026-09'");
});

it('points every aria-controls at an element that exists, whatever the tab and whether a row is open', function (): void {
    $page = visit('/statistics?tab=items')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['items']));

    $dangling = "[...document.querySelectorAll('[aria-controls]')].filter((element) => document.getElementById(element.getAttribute('aria-controls')) === null).length";

    // Rows closed, then one open: the open row has its series, the closed ones name nothing.
    $page->assertScript("document.querySelectorAll('[data-testid=\"toggle-series\"]').length > 0")
        ->assertScript("{$dangling} === 0")
        ->assertScript("document.querySelectorAll('[data-testid=\"toggle-series\"][aria-controls]').length === 0");

    $page->script("document.querySelector('[data-testid=\"toggle-series\"]').click()");
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"item-series\"]')"));

    $page->assertScript("{$dangling} === 0")
        ->assertScript("document.querySelectorAll('[data-testid=\"toggle-series\"][aria-controls]').length === 1")
        ->assertScript("document.getElementById(document.querySelector('[data-testid=\"toggle-series\"][aria-controls]').getAttribute('aria-controls')) === document.querySelector('[data-testid=\"item-series\"]')");

    // The tabs: a trigger names its panel only when the panel is there.
    $page->assertScript("document.querySelectorAll('[role=\"tab\"][aria-controls]').length === 1")
        ->assertScript("document.querySelector('[role=\"tab\"][aria-controls]').dataset.tab === 'items'");
});

it('shows the year that was asked for in the picker even when no month of it is closed', function (): void {
    $page = visit('/statistics?tab=year-over-year&year=1950')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript("document.querySelector('#statistics-year')?.innerText.trim() !== ''"));

    $page->assertScript("document.querySelector('#statistics-year').innerText.trim() === '1950'")
        ->assertScript("document.querySelector('[data-testid=\"year-panel\"]').innerText.includes('0 months')");
});

it('flags the month whose transfer was set by hand', function (): void {
    $page = visit('/statistics')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['overview']));

    // September only: its row has the flag, the figure and the reason; no other row has one.
    $page->assertScript("document.querySelectorAll('[data-testid=\"override-flag\"]').length === 1")
        ->assertScript("document.querySelector('[data-month=\"2026-09\"]').dataset.override === 'true'")
        ->assertScript("document.querySelector('[data-month=\"2026-09\"]').innerText.includes('Set by hand') && document.querySelector('[data-month=\"2026-09\"]').innerText.includes('SEK\u00a09,000.00')")
        ->assertScript("document.querySelector('[data-month=\"2026-10\"]').dataset.override === 'false' && !document.querySelector('[data-month=\"2026-10\"]').innerText.includes('Set by hand')")
        ->assertScript("document.querySelector('[data-testid=\"override-notes\"]').innerText.includes('Alex paid the deposit')")
        // The amounts of a month add up to the shared amount, written out above the table and not in it.
        ->assertScript("document.querySelector('[data-testid=\"overview-table\"]').innerText.includes('add up to the shared amount') === false && document.querySelector('[data-testid=\"overview-panel\"]').innerText.includes('add up to the shared amount')");
});

it('fits an overview of four people, two of them only in the latest month', function (int $width): void {
    $kim = User::factory()->inHousehold($this->household)->create(['name' => 'Kim']);
    $robin = User::factory()->inHousehold($this->household)->create(['name' => 'Robin']);
    $latest = CostMonth::query()->where('household_id', $this->household->id)->where('month', '2026-11-01')->sole();

    CostMonthMember::factory()->for($latest, 'month')->for($kim)->create(['calculated_minor' => 250000]);
    CostMonthMember::factory()->for($latest, 'month')->for($robin)->create(['kind' => ContributionKind::Fixed, 'fixed_minor' => 150000, 'calculated_minor' => 150000]);
    $kim->forceFill(['deactivated_at' => now()])->save();

    $page = visit('/statistics')->resize($width, 900)->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['overview']));

    // A column per person, the deactivated one too; the table scrolls inside its box and the page does not.
    $page->assertScript("document.querySelectorAll('[data-testid=\"overview-table\"] thead th[data-member]').length === 4")
        ->assertScript("document.querySelector('[data-month=\"2026-11\"]').innerText.includes('SEK\u00a02,500.00')")
        // The dash is hidden from a screen reader, which is told what it means instead.
        ->assertScript("document.querySelector('[data-month=\"2026-10\"] td[data-member=\"{$kim->id}\"] [aria-hidden=\"true\"]').innerText === '–'")
        ->assertScript("document.querySelector('[data-month=\"2026-10\"] td[data-member=\"{$kim->id}\"] .sr-only').innerText.trim() === 'Not part of this month'")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
})->with([375, 1280]);

it('names who pays the bills, and who paid them in an earlier month', function (): void {
    $alex = User::query()->where('name', 'like', 'Alex%')->sole();
    $october = CostMonth::query()->where('household_id', $this->household->id)->where('month', '2026-10-01')->sole();
    $october->participants()->delete();
    $october->forceFill(['payer_id' => $alex->id])->save();
    CostMonthMember::factory()->for($october, 'month')->for($this->member)->create(['calculated_minor' => 300000]);

    $page = visit('/statistics')->on()->desktop()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['overview']));

    $cell = fn (string $row, User $person): string => "document.querySelector('[data-testid=\"overview-table\"] {$row} [data-member=\"{$person->id}\"]').innerText";

    $page->assertScript($cell('thead', $this->member).".includes('Pays the bills')")
        ->assertScript('!'.$cell('thead', $alex).".includes('Pays the bills')")
        ->assertScript($cell('[data-month="2026-10"]', $alex).".includes('Paid the bills')")
        // Said only where it differs from the header.
        ->assertScript('!'.$cell('[data-month="2026-10"]', $this->member).".includes('Paid the bills')")
        ->assertScript('!'.$cell('[data-month="2026-11"]', $this->member).".includes('Paid the bills')");
});

it('keeps the first column in sight while a table is scrolled sideways', function (string $tab, string $colorScheme): void {
    $page = visit('/statistics?tab='.$tab.($tab === 'changes' ? '&since=2025-10' : ''))->on()->mobile();
    $page->script("document.documentElement.classList.toggle('dark', '{$colorScheme}' === 'dark')");
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY[$tab]));

    expect($page->script(firstColumnStaysScript()))->toBe([]);
})->with(['overview', 'items', 'changes', 'year-over-year', 'utilities', 'interest'])->with(['light', 'dark']);

it('gives the head cells of the loan parts one look', function (string $colorScheme): void {
    $page = visit('/statistics?tab=interest')->on()->mobile()->assertNoSmoke();
    $page->script("document.documentElement.classList.toggle('dark', '{$colorScheme}' === 'dark')");
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['interest']));
    $page->click('[data-testid="interest-parts"] summary');
    $page->script("document.querySelector('[data-testid=\"interest-parts\"]').scrollIntoView()");
    $page->screenshot(false, 'loan-parts-'.$colorScheme);

    // The first cell stays in sight and so has a background of its own: the head around it has the same.
    $page->assertScript("(() => { const head = document.querySelector('[data-testid=\"interest-parts\"] thead'); return getComputedStyle(head).backgroundColor === getComputedStyle(head.querySelector('th')).backgroundColor; })()");
})->with(['light', 'dark']);

it('tells an increase and a decrease by arrows and signs as well as colour', function (): void {
    $page = visit('/statistics?tab=changes&since=2026-05')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['changes']));

    // The rent rose by 1 000 kronor, the streaming service ended, the dog insurance is new.
    $up = "document.querySelector('[data-item=\"Avgift\"] [data-direction]')";
    $down = "document.querySelector('[data-item=\"Netflix\"] [data-direction]')";

    $page->assertScript("{$up}.dataset.direction === 'up' && {$up}.querySelector('[data-testid=\"change-amount\"]').innerText === '+SEK\u00a01,000.00'")
        ->assertScript("{$up}.querySelector('svg') !== null && {$up}.textContent.includes('Increase')")
        ->assertScript("{$down}.dataset.direction === 'down' && {$down}.querySelector('[data-testid=\"change-amount\"]').innerText === '-SEK\u00a0179.00'")
        ->assertScript("{$down}.querySelector('svg') !== null && {$down}.textContent.includes('Decrease')")
        ->assertScript("document.querySelector('[data-item=\"Netflix\"]').dataset.status === 'ended' && document.querySelector('[data-item=\"Netflix\"]').innerText.includes('Ended')")
        ->assertScript("document.querySelector('[data-item=\"Hundförsäkring\"]').dataset.status === 'new'")
        // An item that did not move says so.
        ->assertScript("document.querySelector('[data-item=\"Post 3\"]').dataset.status === 'unchanged'")
        ->assertScript("document.querySelector('[data-testid=\"total-change\"] [data-testid=\"change-amount\"]').innerText.startsWith('+SEK')")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});

it('tells the bank figures from the projection by more than colour', function (): void {
    $page = visit('/statistics?tab=interest')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['interest']));

    // 12 months before and after the current month: the bank has reported up to October, the rest is projected.
    $page->assertScript("document.querySelector('[data-testid=\"interest-table\"] [data-month=\"2026-05\"]').dataset.basis === 'actual'")
        ->assertScript("document.querySelector('[data-testid=\"interest-table\"] [data-month=\"2026-05\"]').innerText.includes('Bank figures')")
        ->assertScript("document.querySelector('[data-testid=\"interest-table\"] [data-month=\"2027-03\"]').dataset.basis === 'projected'")
        ->assertScript("document.querySelector('[data-testid=\"interest-table\"] [data-month=\"2027-03\"]').innerText.includes('Projected')")
        ->assertScript("document.querySelector('[data-testid=\"stacked-bar-faded\"]').innerText === 'Lighter bars: Projected or partly projected'")
        ->assertScript("document.querySelector('[data-testid=\"lump-sum-note\"]').innerText.includes('A lump sum paid off in a what-if is not included')")
        ->assertScript("document.querySelector('[data-testid=\"stacked-bar-data\"]').textContent.includes('(Projected or partly projected)')")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});

it('says why there is nothing to show', function (): void {
    $empty = Household::factory()->create(['name' => 'Empty', 'base_currency' => 'SEK']);
    $other = User::factory()->inHousehold($empty)->create(['name' => 'Ensam', 'locale' => 'en']);
    User::factory()->inHousehold($empty)->create(['name' => 'Partner']);
    $empty->update(['payer_id' => $other->id]);
    $this->actingAs($other);

    $page = visit('/statistics')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"statistics-empty\"]')"));

    $page->assertScript("document.querySelector('[data-testid=\"statistics-empty\"]').dataset.reason === 'closed-months'")
        ->assertScript("document.querySelector('[data-testid=\"statistics-empty\"]').innerText.includes('Statistics read the months you have closed')")
        ->assertScript("document.querySelector('[data-testid=\"statistics-empty\"] a').getAttribute('href') === '/months'");

    // The interest has its own state: no mortgage.
    $page->click('[data-tab="interest"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"statistics-empty\"][data-reason=\"mortgage\"]')"));
    $page->assertScript("document.querySelector('[data-testid=\"statistics-empty\"] a').getAttribute('href') === '/mortgage'")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});

it('shows the page in Swedish', function (): void {
    $this->member->update(['locale' => 'sv']);

    $page = visit('/statistics?tab=changes&since=2026-05')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript(STATISTICS_READY['changes']));

    $page->assertScript("document.querySelector('h1').innerText === 'Statistik'")
        ->assertScript("document.querySelector('[data-tab=\"year-over-year\"]').innerText === 'År mot år'")
        ->assertScript("document.querySelector('[data-item=\"Netflix\"]').innerText.includes('Upphörde')")
        ->assertScript("document.querySelector('[data-testid=\"changes-summary\"]').innerText.includes('maj 2026')");
});
