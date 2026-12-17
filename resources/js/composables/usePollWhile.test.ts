import { mount } from '@vue/test-utils';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { defineComponent, h, ref } from 'vue';
import { usePollWhile } from '@/composables/usePollWhile';

beforeEach(() => {
    vi.useFakeTimers();
});

afterEach(() => {
    vi.useRealTimers();
});

/** A component that polls while `active` is true. */
function polling(active: { value: boolean }, tick: () => void | Promise<void>) {
    return mount(
        defineComponent({
            setup() {
                usePollWhile(() => active.value, tick, 1000);

                return () => h('div');
            },
        }),
    );
}

describe('usePollWhile', () => {
    it('asks every interval while active and stops when it is not', async () => {
        const active = ref(true);
        const tick = vi.fn();

        polling(active, tick);
        await vi.advanceTimersByTimeAsync(3000);

        expect(tick).toHaveBeenCalledTimes(3);

        active.value = false;
        await vi.advanceTimersByTimeAsync(5000);

        expect(tick).toHaveBeenCalledTimes(3);

        active.value = true;
        await vi.advanceTimersByTimeAsync(2000);

        expect(tick).toHaveBeenCalledTimes(5);
    });

    it('does not start while nothing is pending', async () => {
        const tick = vi.fn();

        polling(ref(false), tick);
        await vi.advanceTimersByTimeAsync(10000);

        expect(tick).not.toHaveBeenCalled();
    });

    it('clears its timer when the component unmounts', async () => {
        const tick = vi.fn();
        const wrapper = polling(ref(true), tick);

        await vi.advanceTimersByTimeAsync(1000);
        wrapper.unmount();
        await vi.advanceTimersByTimeAsync(5000);

        expect(tick).toHaveBeenCalledTimes(1);
        expect(vi.getTimerCount()).toBe(0);
    });

    it('waits for a slow call before it calls again', async () => {
        let finish: () => void = () => undefined;
        const tick = vi.fn(
            () =>
                new Promise<void>((resolve) => {
                    finish = resolve;
                }),
        );

        polling(ref(true), tick);
        await vi.advanceTimersByTimeAsync(3000);

        expect(tick).toHaveBeenCalledTimes(1);

        finish();
        await vi.advanceTimersByTimeAsync(1000);

        expect(tick).toHaveBeenCalledTimes(2);
    });
});
