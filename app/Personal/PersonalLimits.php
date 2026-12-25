<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\LineConverter;
use App\Money\Currencies;
use App\Money\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * What the personal tables have room for. A text, amount, percent or month they are not for is the caller's mistake, stopped before the
 * database, whose errors repeat the row in the logs. The messages never tell the value.
 *
 * `NAME_LENGTH` and `COMMENT_LENGTH` in `resources/js/lib/personal.ts` have the same numbers.
 */
final class PersonalLimits
{
    /** The most characters the name of a payment or a line may have. */
    public const int NAME_LENGTH = 100;

    /** The most characters a payment's comment or a line's note may have. */
    public const int COMMENT_LENGTH = 500;

    public static function assertTexts(#[SensitiveParameter] string $name, #[SensitiveParameter] ?string $comment): void
    {
        throw_if(mb_strlen($name) > self::NAME_LENGTH, InvalidArgumentException::class, 'The name is too long.');
        self::assertComment($comment);
    }

    public static function assertComment(#[SensitiveParameter] ?string $comment): void
    {
        throw_if(mb_strlen($comment ?? '') > self::COMMENT_LENGTH, InvalidArgumentException::class, 'The comment is too long.');
    }

    public static function assertAmount(#[SensitiveParameter] Money $amount): void
    {
        self::assertMinor($amount->minor);
        throw_unless(Currencies::exists($amount->currency), InvalidArgumentException::class, 'The currency of the amount does not exist.');
    }

    /**
     * An amount in the currency of what it belongs to.
     */
    public static function assertMinor(#[SensitiveParameter] int $minor): void
    {
        throw_if($minor < 0 || $minor > LineConverter::MAX_BASE_MINOR, InvalidArgumentException::class, 'The amount is below zero or too large.');
    }

    /**
     * A plain decimal string from 0 to 100, with no more decimals than its column.
     */
    public static function assertPercent(#[SensitiveParameter] string $percent, int $decimals): void
    {
        $isPlain = preg_match('/^\d{1,3}(\.\d{1,'.$decimals.'})?$/D', $percent) === 1 && is_numeric($percent);
        throw_if(! $isPlain || bccomp($percent, '100', $decimals) > 0, InvalidArgumentException::class, 'The percent is not a decimal number from 0 to 100, or has too many decimals.');
    }

    public static function assertMonth(CarbonImmutable $month): void
    {
        throw_if($month->year < 1900 || $month->year > 2100, InvalidArgumentException::class, 'A month is from 1900 to 2100.');
    }
}
