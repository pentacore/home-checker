import { router } from '@inertiajs/vue3';

/**
 * Keeps `<html lang>` on the language of the page shown. The server writes it on a full load only, and a visit after a
 * change of language, or back to an earlier page, brings other texts: hyphenation and screen readers go by it.
 */
export function initializeDocumentLanguage(): void {
    const follow = (locale: unknown): void => {
        document.documentElement.lang = String(locale);
    };

    router.on('success', (event) => follow(event.detail.page.props.locale));
    router.on('navigate', (event) => follow(event.detail.page.props.locale));
}
