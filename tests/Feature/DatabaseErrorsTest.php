<?php

declare(strict_types=1);

use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtDraft;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtRate;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\PersonalHome;

/*
 * PostgreSQL repeats values in its errors: the whole row for a check, the key for a unique index or a foreign key, and the
 * text itself for one it cannot read. None of it may reach the log, and what finds the fault must.
 */

/**
 * A connection of its own, outside the transaction of the test, so that a commit is a real one. Its tables are temporary.
 */
function probeConnection(): Connection
{
    config(['database.connections.probe' => config('database.connections.pgsql')]);
    $connection = DB::connection('probe');
    $connection->unprepared(<<<'SQL'
        CREATE TEMP TABLE probe_kinds (name text PRIMARY KEY);
        CREATE TEMP TABLE probes (
            id uuid,
            name text CONSTRAINT probes_name_unique UNIQUE,
            amount integer CONSTRAINT probes_amount_small CHECK (amount < 1000000),
            place text NOT NULL DEFAULT 'home',
            kind text CONSTRAINT probes_kind_foreign REFERENCES probe_kinds,
            later text CONSTRAINT probes_later_foreign REFERENCES probe_kinds DEFERRABLE INITIALLY DEFERRED,
            day date,
            extra jsonb
        );
        INSERT INTO probes (name) VALUES ('Hemlig');
    SQL);

    return $connection;
}

afterEach(function (): void {
    DB::purge('probe');
});

/**
 * @return array{Throwable, string} what was thrown, and the log of reporting it
 */
function reportedFailure(Closure $write): array
{
    $caught = null;
    $log = loggedDuring(function () use ($write, &$caught): void {
        try {
            $write();
        } catch (Throwable $throwable) {
            $caught = $throwable;
            report(new RuntimeException('Something around it failed.', 0, $throwable));
        }
    });

    // The log holds the exception as JSON, with a backslash before each quote.
    return [$caught ?? throw new LogicException('Nothing failed.'), str_replace('\\"', '"', $log)];
}

/**
 * Everything the exception and those before it can tell a log, a failed job or a console.
 */
function everythingToldBy(Throwable $throwable): string
{
    $told = (string) $throwable;

    for ($e = $throwable; $e instanceof Throwable; $e = $e->getPrevious()) {
        $told .= "\n".$e->getMessage();
        $told .= $e instanceof PDOException ? "\n".json_encode($e->errorInfo, JSON_THROW_ON_ERROR) : '';
    }

    return $told;
}

it('keeps a debt that a constraint refuses out of the log', function (): void {
    $sam = User::factory()->create();
    DB::statement('ALTER TABLE personal_debts ADD CONSTRAINT personal_debts_probe CHECK (false)');

    // Made here, so that the trace has no call of the test with the values.
    $draft = new DebtDraft('Hemlig skuld', DebtKind::Loan, Money::of(7654321, 'SEK'), PersonalHome::month('2026-12'), new DebtRate(PersonalHome::month('2026-12'), '12', 0), PersonalHome::plan('2026-12', 100000), 'Tyst text', false);

    [$caught, $log] = reportedFailure(fn () => resolve(DebtEditor::class)->create($sam, $draft));

    expect($caught)->toBeInstanceOf(QueryException::class)
        ->and($log)->toContain('Something around it failed.')
        ->toContain('SQLSTATE[23514]')
        ->toContain('personal_debts_probe')
        ->toContain('relation "personal_debts"')
        ->toContain('insert into "personal_debts"')
        ->toContain(class_basename(DebtEditor::class))
        ->not->toContain('Hemlig')
        ->not->toContain('Tyst')
        ->not->toContain('7654321')
        ->and(everythingToldBy($caught))->not->toContain('Hemlig')
        ->not->toContain('Tyst')
        ->not->toContain('7654321');
});

it('says which constraint or type refused a write, and not the values', function (array $row, string $state, string $told): void {
    $connection = probeConnection();

    [$caught, $log] = reportedFailure(fn () => $connection->table('probes')->insert($row));

    expect($caught)->toBeInstanceOf(QueryException::class)
        ->and($caught->getCode())->toBe($state)
        ->and($caught->errorInfo[0] ?? null)->toBe($state);

    foreach ([$log, everythingToldBy($caught)] as $text) {
        expect($text)->toContain("SQLSTATE[{$state}]")
            ->toContain($told)
            ->toContain('insert into "probes"')
            ->not->toContain('Hemlig')
            ->not->toContain('Tyst')
            ->not->toContain('7654321');
    }
})->with([
    'a check' => [['name' => 'Tyst', 'amount' => 7654321], '23514', 'relation "probes" violates check constraint "probes_amount_small"'],
    'a unique index' => [['name' => 'Hemlig'], '23505', 'unique constraint "probes_name_unique"'],
    'a foreign key' => [['kind' => 'Hemlig'], '23503', 'table "probes" violates foreign key constraint "probes_kind_foreign"'],
    'a missing value' => [['name' => 'Tyst', 'place' => null], '23502', 'null value in column "place" of relation "probes"'],
    'a text for a number' => [['amount' => 'Hemlig'], '22P02', 'invalid input syntax for type integer'],
    'a text with quotes and lines' => [['id' => "a\" b\nHemlig\nDETAIL:  Key (Tyst)=(\"7654321\")"], '22P02', 'invalid input syntax for type uuid'],
    'a number too large' => [['amount' => 7654321000000], '22003', 'out of range for type integer'],
    'a day there is not' => [['day' => '7654321-13-45'], '22008', 'date/time field value out of range'],
    'a broken document' => [['extra' => '{"Hemlig": Tyst'], '22P02', 'invalid input syntax for type json'],
]);

it('keeps the index and its columns, which tell where a repeated value was', function (): void {
    $connection = probeConnection();

    [$caught] = reportedFailure(fn () => $connection->table('probes')->insert(['name' => 'Hemlig']));

    expect($caught)->toBeInstanceOf(UniqueConstraintViolationException::class)
        ->index->toBe('probes_name_unique')
        ->columns->toBe(['name'])
        ->and($caught->getMessage())->toContain('Key (name)');
});

it('leaves out the values of a constraint that is checked at the commit', function (Closure $write): void {
    $connection = probeConnection();

    [$caught, $log] = reportedFailure(fn () => $write($connection));

    foreach ([$log, everythingToldBy($caught)] as $text) {
        expect($text)->toContain('SQLSTATE[23503]')
            ->toContain('probes_later_foreign')
            ->not->toContain('Hemlig');
    }

    expect($caught)->toBeInstanceOf(PDOException::class)
        ->and($caught->getCode())->toBe('23503');
})->with([
    'of a transaction' => [fn (Connection $connection) => $connection->transaction(fn () => $connection->table('probes')->insert(['later' => 'Hemlig']))],
    'by hand' => [function (Connection $connection): void {
        $connection->beginTransaction();
        $connection->table('probes')->insert(['later' => 'Hemlig']);
        $connection->commit();
    }],
]);

it('keeps the whole message of an error that repeats no value', function (): void {
    [$caught] = reportedFailure(fn () => probeConnection()->table('probes')->select('nothing')->get());

    expect($caught)->toBeInstanceOf(QueryException::class)
        ->and($caught->getMessage())->toContain('SQLSTATE[42703]')
        ->toContain('column "nothing" does not exist');
});
