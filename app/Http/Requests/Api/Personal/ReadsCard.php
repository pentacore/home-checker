<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

/**
 * The `debt_id` of a request about something a card may have paid. Whether it is one of the caller's is for the controller.
 */
trait ReadsCard
{
    /**
     * The card that paid; null for none. Whether one was sent at all is for `has()`.
     */
    public function cardId(): ?string
    {
        return $this->filled('debt_id') ? $this->string('debt_id')->toString() : null;
    }
}
