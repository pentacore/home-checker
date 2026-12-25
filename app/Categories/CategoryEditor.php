<?php

declare(strict_types=1);

namespace App\Categories;

use App\Categories\Exceptions\CategoryRefused;
use App\Households\Household;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The only way to change a household's categories.
 *
 * Each change is one transaction that first locks the household, since the names, the order and the limit are about all of
 * its categories, and then goes by the row as it is stored, never by the model it was given. Whatever is refused leaves
 * nothing behind. Nothing here tells how many things have a category, or whose they are.
 */
final readonly class CategoryEditor
{
    /**
     * Adds a category last in the list. When a removed one has the name, whatever its case, that one comes back as it was.
     *
     * @throws CategoryRefused when the name is in use, or the household has as many as it can have
     */
    public function create(Household $household, string $name): Category
    {
        return DB::transaction(function () use ($household, $name): Category {
            $locked = Household::lockForWrites($household->id);
            $namesake = $this->named($locked, $name);

            if ($namesake instanceof Category) {
                throw_if($namesake->removed_at === null, CategoryRefused::nameTaken());

                return $this->bringBack($locked, $namesake);
            }

            return $locked->categories()->create(['name' => $name, 'sort_order' => $this->nextPosition($locked)]);
        });
    }

    /**
     * @throws CategoryRefused when another category has the name, removed or not
     * @throws ModelNotFoundException when the category is gone by now
     */
    public function rename(Category $category, string $name): Category
    {
        return DB::transaction(function () use ($category, $name): Category {
            [$household, $current] = $this->lock($category);
            $namesake = $this->named($household, $name);

            if ($namesake instanceof Category && ! $namesake->is($current)) {
                throw $namesake->removed_at === null ? CategoryRefused::nameTaken() : CategoryRefused::nameOfRemoved();
            }

            $current->update(['name' => $name]);

            return $current;
        });
    }

    /**
     * Moves a category to a place in the list of those that can be chosen, 1 being the first. A place past the end is the
     * last. The others keep their order.
     *
     * @throws CategoryRefused when the category is removed
     * @throws ModelNotFoundException when the category is gone by now
     */
    public function move(Category $category, int $position): Category
    {
        return DB::transaction(function () use ($category, $position): Category {
            [$household, $current] = $this->lock($category);
            throw_if($current->removed_at !== null, CategoryRefused::removedHasNoPosition());

            $order = $household->categories()->whereNull('removed_at')->whereKeyNot($current->id)->get()->all();
            array_splice($order, max($position, 1) - 1, 0, [$current]);

            foreach ($order as $index => $each) {
                $each->update(['sort_order' => $index + 1]);
            }

            return $current;
        });
    }

    /**
     * Takes a category out of what can be chosen. What has it keeps it. One that is removed already stays as it is.
     *
     * @throws ModelNotFoundException when the category is gone by now
     */
    public function remove(Category $category): Category
    {
        return DB::transaction(function () use ($category): Category {
            [, $current] = $this->lock($category);

            if ($current->removed_at === null) {
                $current->update(['removed_at' => now()]);
            }

            return $current;
        });
    }

    /**
     * Brings a removed category back, last in the list. One that is not removed stays as it is.
     *
     * @throws CategoryRefused when the household has as many as it can have
     * @throws ModelNotFoundException when the category is gone by now
     */
    public function restore(Category $category): Category
    {
        return DB::transaction(function () use ($category): Category {
            [$household, $current] = $this->lock($category);

            return $current->removed_at === null ? $current : $this->bringBack($household, $current);
        });
    }

    private function bringBack(Household $household, Category $removed): Category
    {
        $removed->update(['removed_at' => null, 'sort_order' => $this->nextPosition($household)]);

        return $removed;
    }

    /**
     * The `sort_order` of one more category that can be chosen.
     *
     * @throws CategoryRefused when there is no room for it
     */
    private function nextPosition(Household $household): int
    {
        $inUse = $household->categories()->whereNull('removed_at');
        throw_if($inUse->count() >= Category::LIMIT, CategoryRefused::tooMany());

        return (int) $inUse->max('sort_order') + 1;
    }

    /**
     * The category with the name, removed or not. The database decides what the same name is, as its unique index does.
     */
    private function named(Household $household, string $name): ?Category
    {
        return $household->categories()->whereRaw('lower(name) = lower(?)', [$name])->first();
    }

    /**
     * The household, locked, and the category as it is stored now.
     *
     * @return array{Household, Category}
     */
    private function lock(Category $category): array
    {
        $household = Household::lockForWrites($category->household_id);

        return [$household, $household->categories()->findOrFail($category->id)];
    }
}
