import { usePage } from '@inertiajs/vue3';

export type Replacements = Record<string, string | number>;

export type Translate = (key: string, replacements?: Replacements) => string;

const escapeRegExp = (value: string): string =>
    value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

/**
 * Replaces `:name` placeholders the way Laravel does, longest names first so
 * `:names` is never cut short by `:name`. A single pass, so a replacement
 * value is never expanded again.
 */
const replacePlaceholders = (
    text: string,
    replacements: Replacements,
): string => {
    const names = Object.keys(replacements).sort((a, b) => b.length - a.length);

    if (names.length === 0) {
        return text;
    }

    const pattern = new RegExp(`:(${names.map(escapeRegExp).join('|')})`, 'g');

    return text.replace(pattern, (_match, name: string) =>
        String(replacements[name]),
    );
};

/**
 * The translation of an English key from the JSON file shared by the server.
 * A key that is missing falls back to itself, so a string is never blank.
 */
export function useTranslate(): { t: Translate } {
    const page = usePage();

    const t: Translate = (key, replacements) => {
        const translations = page.props.translations as
            | Record<string, unknown>
            | undefined;
        const found =
            translations && Object.hasOwn(translations, key)
                ? translations[key]
                : undefined;
        const text = typeof found === 'string' ? found : key;

        return replacements ? replacePlaceholders(text, replacements) : text;
    };

    return { t };
}
