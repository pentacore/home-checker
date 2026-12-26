import { nextTick } from 'vue';

/**
 * Brings the first field of a form that has an error into view, in case the form is longer than the screen, and gives back the
 * part of the form it is in.
 */
export async function showFieldError(
    form: HTMLElement | null,
): Promise<HTMLElement | null> {
    await nextTick();

    const error = [
        ...(form?.querySelectorAll('[data-slot="input-error"]') ?? []),
    ].find((element) => element.textContent?.trim() !== '');

    const field = error?.parentElement ?? null;

    field?.scrollIntoView({ block: 'center' });

    return field;
}
