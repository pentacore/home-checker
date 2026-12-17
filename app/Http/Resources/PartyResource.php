<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Households\Contact;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A person the ledger can name: a household member or a contact.
 *
 * @property User|Contact $resource
 */
final class PartyResource extends JsonResource
{
    /**
     * @return array{type: 'member'|'contact', id: int, name: string}
     */
    public function toArray(Request $request): array
    {
        return [
            /** `member` for someone with a login in the household, `contact` for someone without. */
            'type' => $this->resource instanceof User ? 'member' : 'contact',
            'id' => $this->resource->id,
            'name' => $this->resource->name,
        ];
    }
}
