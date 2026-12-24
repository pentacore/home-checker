<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Moves the partner of every stored month, with the figures and marks of the transfer, to a row per person, and gives
     * every member the contribution that keeps the months to come as they are. Nothing is calculated again: a closed
     * month's figures are copied and then compared, and one that differs stops the migration, which its transaction then
     * undoes as a whole.
     */
    public function up(): void
    {
        // Nothing may be written between the copy and the drop of the columns.
        DB::statement('LOCK TABLE cost_months, cost_month_lines IN ACCESS EXCLUSIVE MODE');

        DB::statement(<<<'SQL'
            INSERT INTO cost_month_members (cost_month_id, user_id, kind, calculated_minor, override_minor, override_reason, received_at, created_at, updated_at)
            SELECT id, partner_id, 'share', calculated_transfer_minor, transfer_override_minor, transfer_override_reason, transfer_received_at, created_at, updated_at
            FROM cost_months
            SQL);

        DB::statement(<<<'SQL'
            INSERT INTO cost_month_line_shares (cost_month_line_id, user_id, ratio, part_minor)
            SELECT l.id, m.partner_id, l.partner_ratio, l.partner_part_minor
            FROM cost_month_lines l
            JOIN cost_months m ON m.id = l.cost_month_id
            WHERE l.partner_part_minor IS NOT NULL
            SQL);

        // The two members of a household have always shared its costs, so the share starts at the first month anyone can ask
        // for (MonthKey::FIRST_DAY, written out so that a later change of the constant cannot alter this migration). A member who
        // has a contribution keeps it, so going down and up again changes nothing.
        DB::statement(<<<'SQL'
            INSERT INTO member_contributions (user_id, kind, currency, valid_from, created_at, updated_at)
            SELECT u.id, 'share', h.base_currency, CAST('1000-01-01' AS date), ?, ?
            FROM users u
            JOIN households h ON h.id = u.household_id
            WHERE NOT EXISTS (SELECT 1 FROM member_contributions c WHERE c.user_id = u.id)
            SQL, [now(), now()]);

        $this->assertClosedMonthsUnchanged();

        // The checks on the override go with its columns.
        Schema::table('cost_months', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('partner_id');
            $table->dropColumn(['calculated_transfer_minor', 'transfer_override_minor', 'transfer_override_reason', 'transfer_received_at']);
        });

        Schema::table('cost_month_lines', function (Blueprint $table): void {
            $table->dropColumn(['partner_ratio', 'partner_part_minor']);
        });

        Schema::table('households', function (Blueprint $table): void {
            $table->renameColumn('partner_rounding_minor', 'transfer_rounding_minor');
        });
    }

    /**
     * Reverse the migrations.
     *
     * The columns hold one person on a share and nothing else, so a month with other people in it cannot go back. The
     * contributions stay.
     */
    public function down(): void
    {
        DB::statement('LOCK TABLE cost_months, cost_month_lines, cost_month_members, cost_month_line_shares IN ACCESS EXCLUSIVE MODE');

        $month = DB::selectOne(<<<'SQL'
            SELECT m.household_id, TO_CHAR(m.month, 'YYYY-MM') AS month
            FROM cost_months m
            LEFT JOIN cost_month_members p ON p.cost_month_id = m.id
            GROUP BY m.id
            HAVING COUNT(p.id) <> 1 OR BOOL_OR(p.kind <> 'share')
            ORDER BY m.household_id, m.month
            LIMIT 1
            SQL);

        throw_if($month !== null, RuntimeException::class, sprintf(
            'The month %s of household %s does not have exactly one person on a share besides the payer, so it cannot be stored as before.',
            $month->month ?? '',
            $month->household_id ?? '',
        ));

        Schema::table('households', function (Blueprint $table): void {
            $table->renameColumn('transfer_rounding_minor', 'partner_rounding_minor');
        });

        Schema::table('cost_months', function (Blueprint $table): void {
            $table->foreignId('partner_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->bigInteger('calculated_transfer_minor')->nullable();
            $table->bigInteger('transfer_override_minor')->nullable();
            $table->text('transfer_override_reason')->nullable();
            $table->timestampTz('transfer_received_at')->nullable();
        });

        Schema::table('cost_month_lines', function (Blueprint $table): void {
            $table->decimal('partner_ratio', 12, 10)->nullable();
            $table->bigInteger('partner_part_minor')->nullable();
        });

        DB::statement(<<<'SQL'
            UPDATE cost_months m
            SET partner_id = p.user_id,
                calculated_transfer_minor = p.calculated_minor,
                transfer_override_minor = p.override_minor,
                transfer_override_reason = p.override_reason,
                transfer_received_at = p.received_at
            FROM cost_month_members p
            WHERE p.cost_month_id = m.id
            SQL);

        DB::statement(<<<'SQL'
            UPDATE cost_month_lines l
            SET partner_ratio = s.ratio, partner_part_minor = s.part_minor
            FROM cost_month_line_shares s, cost_months m
            WHERE s.cost_month_line_id = l.id AND m.id = l.cost_month_id AND s.user_id = m.partner_id
            SQL);

        DB::statement('DELETE FROM cost_month_line_shares');
        DB::statement('DELETE FROM cost_month_members');

        DB::statement('ALTER TABLE cost_months ALTER COLUMN partner_id SET NOT NULL');
        DB::statement('ALTER TABLE cost_months ADD CONSTRAINT cost_months_override_with_reason CHECK ((transfer_override_minor IS NULL) = (transfer_override_reason IS NULL))');
        DB::statement('ALTER TABLE cost_months ADD CONSTRAINT cost_months_override_not_negative CHECK (transfer_override_minor IS NULL OR transfer_override_minor >= 0)');
    }

    /**
     * Sets every closed month's new rows against the figures it froze: the transfer, the sum of the line parts, and the
     * shared total its lines give (each line's amount less what comes from savings, as a month shows it).
     *
     * Closing froze the shared total and the transfer together. A month with neither shows what its lines give, before and
     * after, so there is nothing to compare. A month with only one of them was shown from its lines before and would show the
     * frozen figure after, so it stops the migration as well.
     *
     * @throws RuntimeException when a figure differs or only one of the two is frozen, naming the month and both figures
     */
    private function assertClosedMonthsUnchanged(): void
    {
        $months = DB::select(<<<'SQL'
            SELECT m.household_id, TO_CHAR(m.month, 'YYYY-MM') AS month,
                   m.calculated_transfer_minor AS old_transfer,
                   (SELECT SUM(p.calculated_minor) FROM cost_month_members p WHERE p.cost_month_id = m.id) AS new_transfer,
                   (SELECT SUM(l.partner_part_minor) FROM cost_month_lines l WHERE l.cost_month_id = m.id) AS old_parts,
                   (SELECT SUM(s.part_minor) FROM cost_month_line_shares s JOIN cost_month_lines l ON l.id = s.cost_month_line_id WHERE l.cost_month_id = m.id) AS new_parts,
                   m.shared_total_minor AS old_shared,
                   CASE WHEN m.shared_total_minor IS NOT NULL THEN
                       (SELECT COALESCE(SUM(COALESCE(l.base_minor, 0) - LEAST(l.from_savings_minor, COALESCE(l.base_minor, 0))), 0) FROM cost_month_lines l WHERE l.cost_month_id = m.id)
                   END AS new_shared
            FROM cost_months m
            WHERE m.status = 'closed'
            ORDER BY m.household_id, m.month
            SQL);

        foreach ($months as $month) {
            throw_if(($month->old_shared === null) !== ($month->old_transfer === null), RuntimeException::class, sprintf(
                'Stopped without changing anything: the closed month %s in household %s has a shared total of %s and a calculated transfer of %s, and a month freezes both or neither.',
                $month->month,
                $month->household_id,
                $month->old_shared === null ? 'none' : $month->old_shared.' minor units',
                $month->old_transfer === null ? 'none' : $month->old_transfer.' minor units',
            ));

            foreach (['transfer' => 'calculated transfer', 'parts' => 'sum of the line parts', 'shared' => 'shared total'] as $figure => $name) {
                // Sums come back as strings, and a missing figure is only equal to a missing one.
                $old = $month->{'old_'.$figure} === null ? 'none' : (string) $month->{'old_'.$figure};
                $new = $month->{'new_'.$figure} === null ? 'none' : (string) $month->{'new_'.$figure};

                throw_if($old !== $new, RuntimeException::class, sprintf(
                    'Stopped without changing anything: the %s of the closed month %s in household %s is %s minor units after the move and was %s before it.',
                    $name,
                    $month->month,
                    $month->household_id,
                    $new,
                    $old,
                ));
            }
        }
    }
};
