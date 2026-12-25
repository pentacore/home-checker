<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Costs\MonthKey;
use App\Models\User;
use App\Personal\PersonalMonthEditor;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('homechecker:open-personal-months')]
#[Description('Open the current personal month for every active member who has started keeping months')]
class OpenPersonalMonthsCommand extends Command
{
    /**
     * Someone who never opened a month is left alone. Exit code 1 when a month could not be opened; the others still get theirs.
     *
     * What is said and logged names the user by id, and the failure by its class and place only: its message may repeat a
     * payment's name or amount.
     */
    public function handle(PersonalMonthEditor $editor): int
    {
        $month = CarbonImmutable::now()->startOfMonth();
        $failed = false;

        $owners = User::query()
            ->whereNull('deactivated_at')
            ->whereNotNull('household_id')
            ->whereHas('personalMonths')
            ->whereDoesntHave('personalMonths', fn (Builder $months): Builder => $months->where('month', $month->toDateString()))
            ->orderBy('id')
            ->get();

        foreach ($owners as $owner) {
            try {
                $editor->open($owner, $month);
                $this->components->info(sprintf('Opened %s for user %d.', MonthKey::format($month), $owner->id));
            } catch (Throwable $throwable) {
                $failed = true;
                $message = sprintf('Could not open the personal month %s for user %d.', MonthKey::format($month), $owner->id);
                Log::error($message, [
                    'user_id' => $owner->id,
                    'month' => MonthKey::format($month),
                    'exception' => $throwable::class,
                    'at' => $throwable->getFile().':'.$throwable->getLine(),
                ]);
                $this->components->error($message);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
