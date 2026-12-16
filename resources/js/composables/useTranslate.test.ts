import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { reactive } from 'vue';
import { useTranslate } from '@/composables/useTranslate';

const page = reactive<{ props: Record<string, unknown> }>({
    props: { locale: 'sv', translations: {} },
});

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
}));

describe('useTranslate', () => {
    beforeEach(() => {
        page.props = {
            locale: 'sv',
            translations: {
                'Log in': 'Logga in',
                'Hello, :name!': 'Hej, :name!',
                'Moved :n of :name': 'Flyttade :n av :name',
                'Total :name :names': ':names och :name',
            },
        };
    });

    it('looks a key up in the shared translations', () => {
        const { t } = useTranslate();

        expect(t('Log in')).toBe('Logga in');
    });

    it('returns the key itself when it is missing', () => {
        const { t } = useTranslate();

        expect(t('Not translated yet')).toBe('Not translated yet');
    });

    it('returns the key when the translations are absent altogether', () => {
        page.props = {};

        const { t } = useTranslate();

        expect(t('Log in')).toBe('Log in');
    });

    it('never returns undefined or throws for odd keys', () => {
        const { t } = useTranslate();

        expect(t('')).toBe('');
        expect(t('constructor')).toBe('constructor');
        expect(t('toString')).toBe('toString');
        expect(t('__proto__')).toBe('__proto__');
    });

    it('replaces a Swedish placeholder', () => {
        const { t } = useTranslate();

        expect(t('Hello, :name!', { name: 'Alex' })).toBe('Hej, Alex!');
    });

    it('replaces placeholders in a missing key too', () => {
        const { t } = useTranslate();

        expect(t('Welcome, :name', { name: 'Sam' })).toBe('Welcome, Sam');
    });

    it('replaces numbers and every occurrence', () => {
        const { t } = useTranslate();

        expect(t(':n and :n', { n: 3 })).toBe('3 and 3');
        expect(t('Moved :n of :name', { n: 2, name: 'Sam' })).toBe(
            'Flyttade 2 av Sam',
        );
    });

    it('replaces the longest placeholder name first', () => {
        const { t } = useTranslate();

        expect(t('Total :name :names', { name: 'a', names: 'b' })).toBe(
            'b och a',
        );
    });

    it('leaves unknown placeholders untouched', () => {
        const { t } = useTranslate();

        expect(t('Hello, :name!', { other: 'x' })).toBe('Hej, :name!');
    });

    it('does not re-expand placeholders inside replacement values', () => {
        const { t } = useTranslate();

        expect(t('Hello, :name!', { name: ':other', other: 'x' })).toBe(
            'Hej, :other!',
        );
    });

    it('follows the translations when the locale changes', () => {
        const { t } = useTranslate();

        page.props = { locale: 'en', translations: { 'Log in': 'Log in' } };

        expect(t('Log in')).toBe('Log in');
        expect(t('Hello, :name!', { name: 'Alex' })).toBe('Hello, Alex!');
    });
});
