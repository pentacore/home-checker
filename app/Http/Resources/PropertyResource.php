<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Mortgage\Property;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Property $resource
 */
final class PropertyResource extends JsonResource
{
    /**
     * @return array{id: int, name: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            /** The name of the home. */
            'name' => $this->resource->name,
        ];
    }
}
