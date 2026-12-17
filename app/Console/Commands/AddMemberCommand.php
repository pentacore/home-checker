<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Costs\HouseholdDefaults;
use App\Households\Household;
use App\Models\User;
use App\Mortgage\AmortisationRuleDefaults;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;

#[Signature("homechecker:add-member {name : The member's name} {email : The login email} {--household= : Id of the household to join; a new one is created without it}")]
#[Description('Add a household member who can log in, creating a household for the first one')]
class AddMemberCommand extends Command
{
    private const int MAX_MEMBERS = 2;

    public function handle(): int
    {
        $input = ['name' => (string) $this->argument('name'), 'email' => (string) $this->argument('email')];
        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->components->error($message);
            }

            return self::FAILURE;
        }

        $householdOption = $this->option('household');
        if ($householdOption !== null && (! is_numeric($householdOption) || Household::query()->find((int) $householdOption) === null)) {
            $this->components->error(sprintf('Household %s does not exist.', (string) $householdOption));

            return self::FAILURE;
        }

        if ($householdOption !== null && $this->isFull((int) $householdOption)) {
            $this->components->error(sprintf('Household %s already has two members.', (string) $householdOption));

            return self::FAILURE;
        }

        $plain = password('Password', required: true, validate: fn (string $value): ?string => $this->passwordError($value));

        $user = DB::transaction(function () use ($householdOption, $input, $plain): ?User {
            if ($householdOption === null) {
                $household = Household::query()->create(['name' => 'Household']);
                HouseholdDefaults::seed($household);
                AmortisationRuleDefaults::seed($household);
                $isFirst = true;
            } else {
                // Lock the row so two concurrent runs cannot both take the last place.
                $household = Household::query()->lockForUpdate()->findOrFail((int) $householdOption);
                if ($household->members()->count() >= self::MAX_MEMBERS) {
                    return null;
                }

                $isFirst = false;
            }

            // Registration is closed, so an account made here is trusted: verified at creation,
            // or the `verified` middleware would lock the member out of every page.
            $user = new User([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $plain,
                'household_id' => $household->id,
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();

            if ($isFirst) {
                $household->update(['payer_id' => $user->id]);
            }

            return $user;
        });

        if (! $user instanceof User) {
            $this->components->error(sprintf('Household %s already has two members.', (string) $householdOption));

            return self::FAILURE;
        }

        $this->components->info(sprintf('Added %s to household %d.', $user->name, (int) $user->household_id));

        return self::SUCCESS;
    }

    private function isFull(int $householdId): bool
    {
        return User::query()->where('household_id', $householdId)->count() >= self::MAX_MEMBERS;
    }

    private function passwordError(string $value): ?string
    {
        $validator = Validator::make(['password' => $value], ['password' => ['required', 'string', Password::default()]]);

        return $validator->fails() ? $validator->errors()->first('password') : null;
    }
}
