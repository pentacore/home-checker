import type { CategoryResource } from '@/typefinder/resources';

/** The ids with one of them a step up (-1) or down (1); null when it cannot go there. */
export function moved(
    ids: number[],
    id: number,
    step: -1 | 1,
): number[] | null {
    const from = ids.indexOf(id);
    const to = from + step;

    return from === -1 || to < 0 || to >= ids.length
        ? null
        : ids.toSpliced(from, 1).toSpliced(to, 0, id);
}

/** The category that can be chosen and has the name, whatever its case, as the server compares them. */
export const namesake = (
    categories: CategoryResource[],
    name: string,
): CategoryResource | undefined =>
    categories.find(
        (category) =>
            !category.removed &&
            category.name.toLowerCase() === name.toLowerCase(),
    );

/** The list with a category that was made or brought back: last of those that can be chosen, before the removed ones. */
export function withMade(
    categories: CategoryResource[],
    made: CategoryResource,
): CategoryResource[] {
    const others = categories.filter(({ id }) => id !== made.id);

    return [
        ...others.filter(({ removed }) => !removed),
        made,
        ...others.filter(({ removed }) => removed),
    ];
}
