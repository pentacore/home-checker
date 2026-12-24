<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\MonthOpener;
use App\Costs\MonthStatus;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberEvent;
use App\Households\MemberIncome;
use App\Households\MemberLink;
use App\Households\MemberNotice;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;

/*
 * The members page on a phone, from the button to the database: the dialogs, the link that is shown once, the way by the
 * password confirmation and back, and the notice of the person concerned.
 */

const NO_DIALOG = "document.querySelector('[role=\"dialog\"]') === null";

/** The refusal has the focus and is inside the screen, and inside its dialog when it is in one. */
const REFUSAL_IN_VIEW = <<<'JS'
    (() => {
        const alert = document.querySelector('[data-testid="api-action-alert"]');

        if (alert === null || !alert.parentElement.contains(document.activeElement)) {
            return false;
        }

        const box = alert.getBoundingClientRect();
        const around = alert.closest('[role="dialog"]')?.getBoundingClientRect() ?? { top: 0, bottom: window.innerHeight };

        return box.height > 0 && box.top >= Math.max(0, around.top) && box.bottom <= Math.min(window.innerHeight, around.bottom);
    })()
    JS;

beforeEach(function (): void {
    config()->set('sanctum.stateful', ['127.0.0.1:*']);
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create();
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'sv']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'email' => 'alex@example.com']);
    $this->household->update(['payer_id' => $this->sam->id]);

    foreach ([$this->sam, $this->alex] as $member) {
        MemberIncome::factory()->for($member)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    }

    $this->actingAs($this->sam)->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()]);
});

/**
 * The page on a phone, once it is drawn. The visit is made in the test itself, since Pest looks for it there to start the browser.
 */
function onPhone(mixed $visit): mixed
{
    $page = $visit->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    return $page;
}

function dialogShows(string $text): string
{
    return waitUntilScript('document.querySelector(\'[role="dialog"]\')?.innerText.includes('.json_encode($text, JSON_THROW_ON_ERROR).')');
}

function pageShows(string $text): string
{
    return waitUntilScript('document.body.innerText.replace(/\s/g, " ").includes('.json_encode($text, JSON_THROW_ON_ERROR).')');
}

function chooseMonthScript(string $field, string $month): string
{
    return "(() => { const month = document.querySelector('{$field}'); month.value = '{$month}'; month.dispatchEvent(new Event('input', { bubbles: true })); })()";
}

function fitsThePhone(mixed $page): void
{
    expect($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
}

it('adds a member with a fixed amount and copies the link', function (): void {
    $page = onPhone(visit('/settings/members'));
    $page->assertSee('Betalar räkningarna')->assertSee('Andel av kostnaderna');
    fitsThePhone($page);

    $page->click('[data-testid="add-member"]');
    $page->script(dialogShows('Lägg till medlem'));

    // Refused in the form first, then by the server.
    $page->type('#member-name', 'Kim')->type('#member-email', 'alex@example.com')->click('[data-testid="save-member"]');
    $page->script(dialogShows('Ange ett belopp över noll'));
    $page->type('#member-amount', '1 500')->click('[data-testid="save-member"]');
    $page->script(dialogShows('används redan'));

    $page->type('#member-email', 'kim@example.com')->click('[data-testid="save-member"]');
    $page->script(dialogShows('Lösenordslänk för Kim'));
    $page->script(dialogShows('gäller i 7 dagar'));
    fitsThePhone($page);

    $kim = User::query()->where('email', 'kim@example.com')->sole();
    expect($kim->contributions()->sole()->only(['kind', 'amount_minor']))->toBe(['kind' => ContributionKind::Fixed, 'amount_minor' => 150000]);

    $url = (string) $page->script("document.querySelector('[data-testid=\"member-link\"]').textContent");
    $token = basename($url);
    expect(MemberLink::query()->usable($token)->sole()->user_id)->toBe($kim->id)
        ->and($page->script('JSON.stringify(window.history.state)'))->not->toContain($token);

    $page->script('window.copied = null; Object.defineProperty(navigator, "clipboard", { configurable: true, value: { writeText: async (text) => { window.copied = text; } } })');
    $page->click('[data-testid="copy-member-link"]');
    $page->script(dialogShows('Kopierad'));
    $page->assertScript('window.copied', $url);

    // Closed, it is nowhere any more, and a reload does not bring it back.
    $page->click('[role="dialog"] button:has-text("Klar")');
    $page->script(waitUntilScript(NO_DIALOG));
    $page->script(pageShows('Bidragsgivare · 1 500,00 kr/mån'));
    expect($page->script('document.documentElement.innerHTML.includes('.json_encode($token).')'))->toBeFalse()
        ->and($page->script('JSON.stringify(document.querySelector("#app").__vue_app__.config.globalProperties.$page).includes('.json_encode($token).')'))->toBeFalse();

    $page->script('window.location.reload()');
    $page->script(pageRenderedScript());
    $page->script(pageShows('Kim'));

    expect($page->script(NO_DIALOG))->toBeTrue();
});

it('copies the link without a clipboard, as over plain http, and marks it when that fails too', function (): void {
    $page = onPhone(visit('/settings/members'));
    $page->script('Object.defineProperty(navigator, "clipboard", { configurable: true, value: undefined })');
    $page->script('window.command = document.execCommand.bind(document); document.execCommand = () => false');
    $page->click('[aria-label="Mer för Alex"]')->click('[role="menuitem"]:has-text("Ny lösenordslänk")');
    $page->script(dialogShows('Lösenordslänk för Alex'));

    $page->click('[data-testid="copy-member-link"]');
    $page->script(dialogShows('Den är markerad'));

    expect($page->script('window.getSelection().toString()'))->toContain('/join/');

    $page->script('document.execCommand = window.command');
    $page->click('[data-testid="copy-member-link"]');
    $page->script(dialogShows('Kopierad'));

    $url = (string) $page->script("document.querySelector('[data-testid=\"member-link\"]').textContent");
    $page->assertScript("document.querySelector('[role=\"dialog\"]').innerText.includes('Den är markerad')", false);

    // What was copied is what a paste gives.
    $page->click('[role="dialog"] button:has-text("Klar")');
    $page->script(waitUntilScript(NO_DIALOG));
    $page->click('[data-testid="add-member"]');
    $page->script(dialogShows('Lägg till medlem'));
    $page->keys('#member-name', 'Control+V');

    expect($page->script("document.querySelector('#member-name').value"))->toBe($url)->toContain('/join/');
});

it('deactivates and reactivates a member', function (): void {
    $page = onPhone(visit('/settings/members'));
    $page->click('[aria-label="Mer för Alex"]')->click('[role="menuitem"]:has-text("Inaktivera")');
    $page->script(dialogShows('Inaktivera Alex?'));
    fitsThePhone($page);
    $page->assertScript("[document.querySelector('#last-month').value, document.querySelector('#last-month').max]", ['2026-12', '2026-12']);

    // Mistyped as years ahead, it is not sent.
    $page->script(chooseMonthScript('#last-month', '2030-12'));
    $page->click('[data-testid="confirm-deactivate"]');
    $page->assertScript("document.querySelector('#last-month').validity.rangeOverflow", true);

    expect($this->alex->fresh()->isActive())->toBeTrue();
    $page->script(chooseMonthScript('#last-month', '2026-12'));

    $page->click('[data-testid="confirm-deactivate"]');
    $page->script(pageShows('Inaktiv sedan december 2026'));
    $page->assertSee('Bidrar till och med december 2026');

    expect($this->alex->fresh()->isActive())->toBeFalse();

    $page->click('button:has-text("Återaktivera")');
    $page->script(pageShows('Förvaltare · Andel av kostnaderna'));
    $page->script(pageShows('Bidrar inte från januari 2027'));

    expect($this->alex->fresh()->isActive())->toBeTrue();
});

it('lets a contribution start in an open month that has passed, and no closed one', function (): void {
    CostMonth::factory()->for($this->household)->create(['month' => '2026-10-01', 'status' => MonthStatus::Closed]);
    CostMonth::factory()->for($this->household)->create(['month' => '2026-11-01']);
    $page = onPhone(visit('/settings/members'));

    $page->click("[data-testid=\"member-{$this->alex->id}\"] button:has-text(\"Bidrag\")");
    $page->script(dialogShows('Vad Alex bidrar med'));
    $page->assertScript("[document.querySelector('#contribution-month').value, document.querySelector('#contribution-month').min]", ['2026-12', '2026-11']);
    $page->click('#contribution-kind')->click('[role="option"]:has-text("Fast belopp")');
    $page->type('#contribution-amount', '2 000');
    $page->script(chooseMonthScript('#contribution-month', '2026-11'));
    $page->click('[data-testid="save-contribution"]');
    $page->script(waitUntilScript(NO_DIALOG));

    expect($this->alex->contributions()->where('valid_from', '2026-11-01')->sole()->amount_minor)->toBe(200000);

    $page->click('[data-testid="add-member"]');
    $page->script(dialogShows('Lägg till medlem'));
    $page->assertScript("[document.querySelector('#member-month').value, document.querySelector('#member-month').min]", ['2026-12', '2026-11']);
    $page->click('[role="dialog"] [data-slot="dialog-close"]');
    $page->script(waitUntilScript(NO_DIALOG));

    // The last month can be the closed one itself.
    $page->click('[aria-label="Mer för Alex"]')->click('[role="menuitem"]:has-text("Inaktivera")');
    $page->script(dialogShows('Inaktivera Alex?'));
    $page->assertScript("[document.querySelector('#last-month').value, document.querySelector('#last-month').min]", ['2026-12', '2026-10']);
});

it('changes a contribution and takes a planned change back', function (): void {
    $page = onPhone(visit('/settings/members'));
    // The payer's own is dormant, and so not offered.
    $page->assertScript("[...document.querySelectorAll('[data-testid=\"member-{$this->sam->id}\"] button')].map((button) => button.innerText.trim())", ['Ändra']);

    $page->click("[data-testid=\"member-{$this->alex->id}\"] button:has-text(\"Bidrag\")");
    $page->script(dialogShows('Vad Alex bidrar med'));
    $page->click('#contribution-kind')->click('[role="option"]:has-text("Fast belopp")');
    $page->type('#contribution-amount', '2 000');
    $page->script(chooseMonthScript('#contribution-month', '2027-02'));
    $page->click('[data-testid="save-contribution"]');
    $page->script(pageShows('2 000,00 kr/mån från februari 2027'));
    fitsThePhone($page);

    $planned = $this->alex->contributions()->where('valid_from', '2027-02-01')->sole();
    expect($planned->amount_minor)->toBe(200000);

    $page->script(waitUntilScript(NO_DIALOG));
    $page->click("[data-testid=\"member-{$this->alex->id}\"] button:has-text(\"Bidrag\")");
    $page->script(dialogShows('Planerade ändringar'));
    $page->click('[data-testid="remove-planned-'.$planned->id.'"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"planned-contributions\"]') === null"));

    expect($planned->fresh())->toBeNull();
});

it('saves the account and the name of a member together', function (): void {
    $page = onPhone(visit('/settings/members'));
    $page->click("[data-testid=\"member-{$this->alex->id}\"] button:has-text(\"Ändra\")");
    $page->script(dialogShows('Ändra Alex'));
    $page->type('#member-name', 'Alexis')->type('#member-email', 'alexis@example.com');
    $page->click('#member-role')->click('[role="option"]:has-text("Bidragsgivare")');
    $page->click('[data-testid="save-member"]');
    $page->script(waitUntilScript(NO_DIALOG));
    $page->script(pageShows('Alexis'));
    $page->script(pageShows('Bidragsgivare · Andel av kostnaderna'));

    $alex = $this->alex->fresh();
    expect([$alex->name, $alex->email, $alex->isManager()])->toBe(['Alexis', 'alexis@example.com', false]);
});

it('leads from an open page by the password and back when the confirmation has expired', function (): void {
    $page = onPhone(visit('/settings/members'));
    $page->click("[data-testid=\"member-{$this->alex->id}\"] button:has-text(\"Ändra\")");
    $page->script(dialogShows('Ändra Alex'));
    $page->type('#member-name', 'Alexis')->type('#member-email', 'alexis@example.com');

    $this->withSession(['auth.password_confirmed_at' => Date::now()->subHours(4)->getTimestamp()]);
    $page->click('[data-testid="save-member"]');
    $page->script(waitUntilScript("window.location.pathname === '/user/confirm-password' && document.querySelector('#password')"));

    // Nothing was saved, not even the name.
    $alex = $this->alex->fresh();
    expect([$alex->name, $alex->email])->toBe(['Alex', 'alex@example.com']);

    $page->type('#password', 'password')->click('[data-test="confirm-password-button"]');
    $page->script(waitUntilScript("window.location.pathname === '/settings/members' && document.querySelector('[data-testid=\"add-member\"]')"));

    // Said on the page, and only this once.
    $page->script(pageShows('Ändringen sparades inte, eftersom lösenordet först behövde bekräftas. Gör den igen.'));
    fitsThePhone($page);
    $page->script('window.location.reload()');
    $page->script(pageRenderedScript());
    $page->assertDontSee('Ändringen sparades inte');
});

it('brings a refusal in a dialog into view', function (string $dialog): void {
    // Changed since the page was opened, so that the server refuses what the page still offers.
    $page = onPhone(visit('/settings/members'));
    $alexRow = "[data-testid=\"member-{$this->alex->id}\"]";

    if ($dialog === 'add') {
        $this->sam->incomes()->delete();
        $page->click('[data-testid="add-member"]');
        $page->script(dialogShows('Lägg till medlem'));
        $page->type('#member-name', 'Kim')->type('#member-email', 'kim@example.com');
        $page->click('#member-kind')->click('[role="option"]:has-text("Andel av kostnaderna")');
        $page->type('#member-income', '1 000');
        [$button, $message] = ['save-member', 'Sam har ingen inkomst'];
    } elseif ($dialog === 'edit') {
        $page->click("{$alexRow} button:has-text(\"Ändra\")");
        $page->script(dialogShows('Ändra Alex'));
        $page->click('#member-role')->click('[role="option"]:has-text("Bidragsgivare")');
        $this->household->update(['payer_id' => $this->alex->id]);
        [$button, $message] = ['save-member', 'betalar räkningarna'];
    } elseif ($dialog === 'contribution') {
        $this->sam->incomes()->delete();
        $page->click("{$alexRow} button:has-text(\"Bidrag\")");
        $page->script(dialogShows('Vad Alex bidrar med'));
        [$button, $message] = ['save-contribution', 'Sam har ingen inkomst'];
    } else {
        $page->click('[aria-label="Mer för Alex"]')->click('[role="menuitem"]:has-text("Inaktivera")');
        $page->script(dialogShows('Inaktivera Alex?'));
        $this->household->update(['payer_id' => $this->alex->id]);
        [$button, $message] = ['confirm-deactivate', 'betalar räkningarna'];
    }

    // As low as a phone with its keyboard out.
    $page->resize(375, 360);

    // The second time the words are the same, and they are shown again.
    foreach ([1, 2] as $ignored) {
        $page->script("document.querySelector('[role=\"dialog\"]').scrollTo(0, 10000)");
        $page->click('[data-testid="'.$button.'"]');
        $page->script(dialogShows($message));
        $page->script(waitUntilScript(REFUSAL_IN_VIEW));
    }

    if (in_array($dialog, ['add', 'contribution'], true)) {
        $page->click('[data-testid="api-action-alert"] a');
        $page->script(waitUntilScript("window.location.pathname === '/settings/household'"));
    } else {
        $page->assertScript("document.querySelector('[data-testid=\"api-action-alert\"] a') === null");
    }
})->with(['add', 'edit', 'contribution', 'deactivate']);

it('says in each dialog that a change would alter a received transfer', function (string $dialog): void {
    $rent = CostItem::factory()->for($this->household)->for(CostGroup::factory()->for($this->household), 'group')->create();
    CostItemVersion::factory()->for($rent, 'item')->create(['amount_minor' => 1040000, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
    $kim = User::factory()->inHousehold($this->household)->contributor()->notContributing()->create(['name' => 'Kim']);
    MemberContribution::factory()->for($kim)->create(['kind' => ContributionKind::Fixed, 'amount_minor' => 180000, 'valid_from' => '2026-11-01']);

    // November and December, both with Alex's transfer received.
    foreach (['2026-11-01', '2026-12-01'] as $month) {
        resolve(MonthOpener::class)->open($this->household->fresh(), CarbonImmutable::parse($month))
            ->participants()->where('user_id', $this->alex->id)->sole()->update(['received_at' => now()]);
    }

    $page = onPhone(visit('/settings/members'));

    if ($dialog === 'add') {
        $page->click('[data-testid="add-member"]');
        $page->script(dialogShows('Lägg till medlem'));
        $page->type('#member-name', 'Robin')->type('#member-email', 'robin@example.com')->type('#member-amount', '1 500');
        $button = 'save-member';
    } elseif ($dialog === 'contribution') {
        $page->click("[data-testid=\"member-{$kim->id}\"] button:has-text(\"Bidrag\")");
        $page->script(dialogShows('Vad Kim bidrar med'));
        $page->type('#contribution-amount', '1 500');
        $button = 'save-contribution';
    } else {
        $page->click('[aria-label="Mer för Kim"]')->click('[role="menuitem"]:has-text("Inaktivera")');
        $page->script(dialogShows('Inaktivera Kim?'));
        $page->script(chooseMonthScript('#last-month', '2026-11'));
        $button = 'confirm-deactivate';
    }

    $page->click('[data-testid="'.$button.'"]');
    $page->script(dialogShows('Överföringen från Alex för 2026-12 är markerad som mottagen, och ändringen skulle ge den ett annat belopp.'));
    $page->script(waitUntilScript(REFUSAL_IN_VIEW));
    fitsThePhone($page);

    expect($this->household->members()->count())->toBe(3)
        ->and($kim->fresh()->isActive())->toBeTrue()
        ->and($kim->contributions()->orderByDesc('valid_from')->firstOrFail()->amount_minor)->toBe(180000);
})->with(['add', 'contribution', 'deactivate']);

it('brings an error of a field into view', function (): void {
    $page = onPhone(visit('/settings/members'));
    $page->click('[data-testid="add-member"]');
    $page->script(dialogShows('Lägg till medlem'));
    $page->type('#member-name', 'Kim')->type('#member-email', 'alex@example.com')->type('#member-amount', '100');
    $page->resize(375, 360);
    $page->click('[data-testid="save-member"]');
    $page->script(dialogShows('används redan'));
    $page->script(waitUntilScript("(() => { const box = document.querySelector('#member-email').getBoundingClientRect(); return box.top >= 0 && box.bottom <= window.innerHeight; })()"));
});

it('brings the refusal of a button far down the page into view', function (): void {
    foreach (range(1, 8) as $number) {
        User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Robin '.$number]);
    }

    $last = User::query()->where('name', 'Robin 8')->sole();
    $page = onPhone(visit('/settings/members'));
    $page->script("document.querySelector('[aria-label=\"Mer för Robin 8\"]').scrollIntoView({ block: 'center' })");

    expect($page->script('window.scrollY'))->toBeGreaterThan(300);

    $last->forceFill(['deactivated_at' => now()])->save();
    $page->click('[aria-label="Mer för Robin 8"]')->click('[role="menuitem"]:has-text("Ny lösenordslänk")');
    $page->script(pageShows('Medlemmen är inaktiverad'));
    $page->script(waitUntilScript(REFUSAL_IN_VIEW));
    // It stays there when the menu has closed and given the focus back.
    $page->wait(1);
    $page->assertScript(REFUSAL_IN_VIEW);
});

it('shows a contributor a notice until it is dismissed, and no settings of the household', function (): void {
    $kim = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Kim']);
    MemberNotice::factory()->create(['user_id' => $kim->id, 'by_user_id' => $this->sam->id, 'kind' => MemberEvent::LinkCreated]);
    $this->actingAs($kim);

    $page = visit('/settings/profile')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->assertSee('Sam skapade en länk för att välja ett nytt lösenord till ditt konto.');
    fitsThePhone($page);
    $page->assertScript("[...document.querySelectorAll('nav[aria-label=\"Inställningar\"] a')].map((link) => link.innerText.trim())", ['Profil', 'Säkerhet', 'API-tokens', 'Utseende']);

    $page->click('[data-testid="dismiss-notices"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"notice-banner\"]') === null"));

    expect(MemberNotice::query()->sole()->seen_at)->not->toBeNull();
});
