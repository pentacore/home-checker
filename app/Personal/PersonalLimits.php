<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\LineConverter;
use App\Money\Currencies;
use App\Money\Money;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * What the personal tables have room for. A text or amount they are not for is the caller's mistake, stopped before the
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
        throw_if($amount->minor < 0 || $amount->minor > LineConverter::MAX_BASE_MINOR, InvalidArgumentException::class, 'The amount is below zero or too large.');
        throw_unless(Currencies::exists($amount->currency), InvalidArgumentException::class, 'The currency of the amount does not exist.');
    }
}
