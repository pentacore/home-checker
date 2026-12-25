<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Categories\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Category $resource
 */
final class CategoryResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, removed: bool}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            /** Whether the category can no longer be chosen. What has it keeps it. */
            'removed' => $this->resource->removed_at !== null,
        ];
    }
}
