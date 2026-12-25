import { useLocalStorage } from '@vueuse/core';
import { computed } from 'vue';
import type { WritableComputedRef } from 'vue';
import { DEFAULT_SORTING, parseSorting, writeSorting } from '@/lib/sorting';
import type { SortKey, Sorting } from '@/lib/sorting';

/** How a list is sorted, remembered in this browser under the list's name. */
export function useSorting(
    list: string,
    keys: SortKey[],
): WritableComputedRef<Sorting> {
    const stored = useLocalStorage(
        `sorting:${list}`,
        writeSorting(DEFAULT_SORTING),
        { writeDefaults: false },
    );

    return computed({
        get: () => parseSorting(stored.value, keys),
        set: (sorting) => {
            stored.value = writeSorting(sorting);
        },
    });
}
