<?php

declare(strict_types=1);

use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeWorkbook;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->workbook = tempnam(sys_get_temp_dir(), 'sheet').'.xlsx';
});

afterEach(function (): void {
    File::delete($this->workbook);
});

it('prints the parity report and exits 0 when everything is explained', function (): void {
    FakeWorkbook::write(FakeWorkbook::sheets(), $this->workbook);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook])
        ->expectsOutputToContain('2026-08')
        ->expectsOutputToContain('2026-11')
        ->expectsOutputToContain('Imported from the sheet, which gave 2580 kr (36 % of its total of 7141 kr, rounded up to ten); the calculation gives 2800 kr.')
        ->expectsOutputToContain('Imported 4 months')
        ->assertExitCode(0);

    expect(CostMonth::query()->count())->toBe(4)
        ->and(CostItem::query()->count())->toBeGreaterThan(5);
});

it('writes nothing on a dry run and says so', function (): void {
    FakeWorkbook::write(FakeWorkbook::sheets(), $this->workbook);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook, '--dry-run' => true])
        ->expectsOutputToContain('2026-10')
        ->expectsOutputToContain('Dry run: nothing was written.')
        ->assertExitCode(0);

    expect(CostMonth::query()->count())->toBe(0)
        ->and(CostItem::query()->count())->toBe(0);
});

it('exits 1 on an unexplained difference', function (): void {
    $sheets = FakeWorkbook::sheets();
    $sheets['Översikt'][3][3] += 5;
    FakeWorkbook::write($sheets, $this->workbook);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook])
        ->expectsOutputToContain('2026-10')
        ->expectsOutputToContain('cannot be explained')
        ->assertExitCode(1);

    expect(CostMonth::query()->count())->toBe(0);
});

it('defaults --through to last month', function (): void {
    FakeWorkbook::write(FakeWorkbook::sheets(), $this->workbook);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook])->assertExitCode(0);

    expect(CostMonth::query()->orderByDesc('month')->firstOrFail()->month->toDateString())->toBe('2026-11-01');

});

it('migrates only up to the month it is given', function (): void {
    FakeWorkbook::write(FakeWorkbook::sheets(), $this->workbook);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook, '--through' => '2026-09'])->assertExitCode(0);

    expect(CostMonth::query()->count())->toBe(2);
});

it('refuses a last month before the first month of the sheet and writes nothing', function (): void {
    FakeWorkbook::write(FakeWorkbook::sheets(), $this->workbook);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook, '--through' => '2026-07'])
        ->expectsOutputToContain('2026-07')
        ->assertExitCode(1);

    expect(CostMonth::query()->count())->toBe(0)
        ->and(CostItem::query()->count())->toBe(0)
        ->and(MemberIncome::query()->count())->toBe(0);
});

it('refuses a month that is not YYYY-MM, a missing file and a second import', function (): void {
    FakeWorkbook::write(FakeWorkbook::sheets(), $this->workbook);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook, '--through' => 'last month'])
        ->expectsOutputToContain('"last month" is not a month as YYYY-MM.')
        ->assertExitCode(1);

    $this->artisan('homechecker:import-sheet', ['file' => '/nowhere/sheet.xlsx'])
        ->expectsOutputToContain('/nowhere/sheet.xlsx')
        ->assertExitCode(1);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook])->assertExitCode(0);
    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook])
        ->expectsOutputToContain('already has cost items')
        ->assertExitCode(1);

    expect(CostMonth::query()->count())->toBe(4);
});

it('picks the household by --household and refuses when it is ambiguous', function (): void {
    FakeWorkbook::write(FakeWorkbook::sheets(), $this->workbook);
    $other = Household::factory()->create(['name' => 'Elsewhere']);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook])
        ->expectsOutputToContain('--household')
        ->assertExitCode(1);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook, '--household' => (string) ($other->id + 100)])
        ->expectsOutputToContain('does not exist')
        ->assertExitCode(1);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook, '--household' => (string) $this->household->id])->assertExitCode(0);

    expect(CostMonth::query()->where('household_id', $this->household->id)->count())->toBe(4)
        ->and(CostMonth::query()->where('household_id', $other->id)->count())->toBe(0);
});

it('lists the group columns it compares and warns for each one the overview lacks', function (): void {
    FakeWorkbook::write(FakeWorkbook::sheets(), $this->workbook);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook, '--dry-run' => true])
        ->expectsOutputToContain('Group columns compared: Avgift, Lån, El, Vatten, Övrigt')
        ->doesntExpectOutputToContain('was not found in Översikt')
        ->assertExitCode(0);

    $sheets = FakeWorkbook::sheets();
    $sheets['Översikt'][0][4] = 'Fee';
    FakeWorkbook::write($sheets, $this->workbook);

    $this->artisan('homechecker:import-sheet', ['file' => $this->workbook, '--dry-run' => true])
        ->expectsOutputToContain('Group columns compared: Lån, El, Vatten, Övrigt')
        ->expectsOutputToContain('The group column Avgift was not found in Översikt and is not compared.')
        ->assertExitCode(0);
});
