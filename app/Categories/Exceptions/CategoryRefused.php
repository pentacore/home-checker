<?php

declare(strict_types=1);

namespace App\Categories\Exceptions;

use App\Categories\Category;
use RuntimeException;

/**
 * The household's categories cannot be changed as asked. Nothing was changed. The message is in the language of the caller,
 * and the API answers with it as a 422. `$field` is the field of the request it is about, when it is one.
 */
final class CategoryRefused extends RuntimeException
{
    private function __construct(string $message, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }

    /**
     * A name is one category's, whatever its case.
     */
    public static function nameTaken(): self
    {
        return new self(__('There is already a category with this name.'), 'name');
    }

    /**
     * Only a new category brings a removed one back: a rename would make two of them one.
     */
    public static function nameOfRemoved(): self
    {
        return new self(__('A removed category has this name. Bring that one back, or choose another name.'), 'name');
    }

    public static function tooMany(): self
    {
        return new self(__('A household can have at most :limit categories. Remove one you no longer need first.', ['limit' => Category::LIMIT]));
    }

    /**
     * The list is of those that can be chosen.
     */
    public static function removedHasNoPosition(): self
    {
        return new self(__('A removed category has no place in the list. Bring it back first.'), 'position');
    }
}
