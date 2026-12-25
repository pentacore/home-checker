import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { useLatestAnswer } from '@/composables/useLatestAnswer';

/** Questions that are answered when the test says so. */
function answers() {
    const open = new Map<string, (answer: string | null) => void>();
    const asked: string[] = [];
    const ask = (question: string): Promise<string | null> => {
        asked.push(question);

        return new Promise((resolve) => open.set(question, resolve));
    };

    return {
        ask,
        asked,
        reply: async (
            question: string,
            answer: string | null = `answer to ${question}`,
        ): Promise<void> => {
            open.get(question)?.(answer);
            await vi.advanceTimersByTimeAsync(0);
        },
    };
}

describe('useLatestAnswer', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('asks once the typing has paused, with what was typed last', async () => {
        const { ask, asked, reply } = answers();
        const { answer, isAsking, request } = useLatestAnswer(ask, 300);

        request('1');
        await vi.advanceTimersByTimeAsync(299);
        request('15');
        await vi.advanceTimersByTimeAsync(299);

        expect(asked).toEqual([]);
        expect(isAsking.value).toBe(true);

        await vi.advanceTimersByTimeAsync(1);
        expect(asked).toEqual(['15']);

        await reply('15');
        expect(answer.value).toBe('answer to 15');
        expect(isAsking.value).toBe(false);
    });

    it('drops an answer that comes after a later question', async () => {
        const { ask, reply } = answers();
        const { answer, isAsking, request } = useLatestAnswer(ask, 300);

        request('1000');
        await vi.advanceTimersByTimeAsync(300);
        request('1500');
        await reply('1000');

        // The later one is not even asked yet, and the page still waits for it.
        expect(answer.value).toBeNull();
        expect(isAsking.value).toBe(true);

        await vi.advanceTimersByTimeAsync(300);
        await reply('1500');
        await reply('1000');
        expect(answer.value).toBe('answer to 1500');
    });

    it('tells the question whether it is still the latest', async () => {
        const checks: (() => boolean)[] = [];
        const { request } = useLatestAnswer((_question: string, isLatest) => {
            checks.push(isLatest);

            return Promise.resolve(null);
        }, 300);

        request('1000');
        await vi.advanceTimersByTimeAsync(300);
        expect(checks[0]?.()).toBe(true);

        request('1500');
        expect(checks[0]?.()).toBe(false);
    });

    it('has no answer after a refusal, or once it is cleared', async () => {
        const { ask, asked, reply } = answers();
        const { answer, isAsking, request, clear } = useLatestAnswer(ask, 300);

        request('1500');
        await vi.advanceTimersByTimeAsync(300);
        await reply('1500');
        request('0');
        await vi.advanceTimersByTimeAsync(300);
        await reply('0', null);
        expect(answer.value).toBeNull();

        request('700');
        await vi.advanceTimersByTimeAsync(300);
        clear();
        await reply('700');
        request('800');
        clear();
        await vi.advanceTimersByTimeAsync(300);

        expect(answer.value).toBeNull();
        expect(isAsking.value).toBe(false);
        expect(asked).toEqual(['1500', '0', '700']);
    });
});
