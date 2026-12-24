import { nextTick } from 'vue';

/** Brings the first field of a form that has an error into view, in case the form is longer than the screen. */
export async function showFieldError(form: HTMLElement | null): Promise<void> {
    await nextTick();

    const error = [
        ...(form?.querySelectorAll('[data-slot="input-error"]') ?? []),
    ].find((element) => element.textContent?.trim() !== '');

    error?.parentElement?.scrollIntoView({ block: 'center' });
}
