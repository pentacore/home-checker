import type { Translate } from '@/composables/useTranslate';

/**
 * A text that depends on a count: the key for exactly one when the count is 1, the other key for every other number
 * (0, 2, 3, ...). Both are English keys of the translation files, the way every key here is, each with its own text
 * and with `:count` in it where the number is said ("`:count item`", "`:count items`"), so a language with other
 * plural rules than "one or many" can still say both. Only used where a count can be 1 and the plain plural reads
 * wrongly; every other `:count` text stays as it is.
 */
export function plural(
    t: Translate,
    count: number,
    one: string,
    other: string,
): string {
    return t(count === 1 ? one : other, { count });
}
