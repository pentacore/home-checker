<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Costs\CostMonth;
use App\Costs\Exceptions\MonthAlreadyExists;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\MonthKey;
use App\Costs\MonthOpener;
use App\Households\Household;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('homechecker:open-months')]
#[Description('Open the current month for every household that has not opened it yet')]
class OpenMonthsCommand extends Command
{
    /**
     * A household that already has the month is left alone, and one that is not ready for it (no payer, no income) is
     * skipped with the reason logged and shown. Exit code 1 when a household failed for any other reason; the others
     * still get their month.
     */
    public function handle(MonthOpener $opener): int
    {
        $month = CarbonImmutable::now()->startOfMonth();
        $failed = false;

        foreach (Household::query()->orderBy('id')->get() as $household) {
            if (CostMonth::query()->where('household_id', $household->id)->where('month', $month->toDateString())->exists()) {
                continue;
            }

            try {
                $opener->open($household, $month);
                $this->components->info(sprintf('Opened %s for household %d (%s).', MonthKey::format($month), $household->id, $household->name));
            } catch (MonthAlreadyExists) {
                // Opened by someone else a moment ago: that is what we wanted.
                continue;
            } catch (MonthCannotBePlanned $reason) {
                $message = sprintf('Skipped household %d (%s): %s', $household->id, $household->name, $reason->getMessage());
                Log::warning($message, ['household_id' => $household->id, 'month' => MonthKey::format($month)]);
                $this->components->warn($message);
            } catch (Throwable $throwable) {
                $failed = true;
                $message = sprintf('Could not open %s for household %d (%s): %s', MonthKey::format($month), $household->id, $household->name, $throwable->getMessage());
                Log::error($message, ['household_id' => $household->id, 'month' => MonthKey::format($month), 'exception' => $throwable]);
                $this->components->error($message);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
