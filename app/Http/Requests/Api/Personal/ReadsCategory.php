<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

/**
 * The `category_id` of a request about something of the caller's own, which `UsableCategory` has let through.
 */
trait ReadsCategory
{
    /**
     * The category that was sent, null for none. Whether one was sent at all is for `has()`.
     */
    public function categoryId(): ?int
    {
        // The rule accepts a numeric string too.
        return $this->filled('category_id') ? $this->integer('category_id') : null;
    }
}
