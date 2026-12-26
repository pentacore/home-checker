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
