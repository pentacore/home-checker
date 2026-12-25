<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\AsExactMoment;
use App\Auth\PasswordResetLinks;
use App\Households\Household;
use App\Households\MemberContribution;
use App\Households\MemberIncome;
use App\Households\MemberLinks;
use App\Households\MemberRole;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Expenses\CardMark;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\PersonalMonth;
use App\Personal\PersonalPay;
use App\Personal\PersonalPayment;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Override;

/**
 * @property int $id
 * @property int|null $household_id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string $locale
 * @property MemberRole $role
 * @property Carbon|null $deactivated_at
 * @property CarbonImmutable|null $sessions_revoked_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'household_id', 'locale'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use Notifiable;
    use PasskeyAuthenticatable;
    use TwoFactorAuthenticatable;

    /**
     * The database's default, so that a user just made has it too.
     *
     * @var array<string, mixed>
     */
    #[Override]
    protected $attributes = [
        'role' => MemberRole::Manager->value,
    ];

    /**
     * An address that is given up or taken leaves no reset link behind, and a new password no one-time link: whoever has an
     * old one could undo it. A query that writes `users.email` or `users.password` past the model has to do the same.
     */
    #[Override]
    protected static function booted(): void
    {
        self::created(fn (User $user) => PasswordResetLinks::forget($user->email));
        self::updated(function (User $user): void {
            if ($user->wasChanged('email')) {
                PasswordResetLinks::forget($user->getRawOriginal('email'), $user->email);
            }

            if ($user->wasChanged('password')) {
                MemberLinks::forget($user);
            }
        });
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * The household the user belongs to; a user outside any household has nothing to show,
     * so the API answers 404 for them.
     *
     * @throws ModelNotFoundException when the user belongs to no household
     */
    public function householdOrFail(): Household
    {
        return $this->household()->firstOrFail();
    }

    /**
     * The household a member's changes are recorded for. The model is not `Audited`, which would put password hashes and
     * two-factor secrets in the trail: `MemberManager` records what may be told with `Audit::record()`.
     */
    public function auditHouseholdId(): ?int
    {
        return $this->household_id;
    }

    /**
     * Income versions, each in force from its `valid_from` date.
     *
     * @return HasMany<MemberIncome, $this>
     */
    public function incomes(): HasMany
    {
        return $this->hasMany(MemberIncome::class);
    }

    /**
     * How the member contributes, each version in force from its `valid_from` date.
     *
     * @return HasMany<MemberContribution, $this>
     */
    public function contributions(): HasMany
    {
        return $this->hasMany(MemberContribution::class);
    }

    /**
     * The person's own payments and extra income: nobody else sees them unless they are shared.
     *
     * @return HasMany<PersonalPayment, $this>
     */
    public function personalPayments(): HasMany
    {
        return $this->hasMany(PersonalPayment::class);
    }

    /**
     * The person's own debts: nobody else sees them unless they are shared.
     *
     * @return HasMany<PersonalDebt, $this>
     */
    public function personalDebts(): HasMany
    {
        return $this->hasMany(PersonalDebt::class);
    }

    /**
     * What the person has bought for themselves: nobody else sees that there is any.
     *
     * @return HasMany<PersonalExpense, $this>
     */
    public function personalExpenses(): HasMany
    {
        return $this->hasMany(PersonalExpense::class);
    }

    /**
     * Which of the person's own cards paid what they have in the ledger: nobody else sees it.
     *
     * @return HasMany<CardMark, $this>
     */
    public function cardMarks(): HasMany
    {
        return $this->hasMany(CardMark::class);
    }

    /**
     * The person's own pay after tax, each version in force from its `valid_from` date. The household's split goes by
     * `incomes()` and never by this.
     *
     * @return HasMany<PersonalPay, $this>
     */
    public function personalPays(): HasMany
    {
        return $this->hasMany(PersonalPay::class);
    }

    /**
     * The months the person has opened, open or closed.
     *
     * @return HasMany<PersonalMonth, $this>
     */
    public function personalMonths(): HasMany
    {
        return $this->hasMany(PersonalMonth::class);
    }

    /**
     * Whether the member has an income in force on a day.
     */
    public function hasIncomeOn(CarbonInterface $day): bool
    {
        return $this->incomes()->where('valid_from', '<=', $day->toDateString())->exists();
    }

    public function isManager(): bool
    {
        return $this->role === MemberRole::Manager;
    }

    public function isActive(): bool
    {
        return $this->deactivated_at === null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'role' => MemberRole::class,
            'deactivated_at' => 'datetime',
            'sessions_revoked_at' => AsExactMoment::class,
        ];
    }
}
