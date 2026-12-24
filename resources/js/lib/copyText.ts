/**
 * Copies a text that `element` shows. A browser gives a page the clipboard only over https, and in a home network the app
 * is used over plain http, so the older copy command is the second way. It copies what is marked, and `element` is on
 * the page already: a field made for it would be outside a dialog, which takes the focus back.
 *
 * Gives false when neither way works. The text is marked then, so that the person can copy it.
 */
export async function copyText(
    text: string,
    element: HTMLElement | null,
): Promise<boolean> {
    try {
        await navigator.clipboard.writeText(text);

        return true;
    } catch {
        // Nothing was awaited when there is no clipboard, so this is still within the tap that Safari asks for.
        return element !== null && copyByCommand(text, element);
    }
}

function copyByCommand(text: string, element: HTMLElement): boolean {
    const selection = window.getSelection();
    selection?.selectAllChildren(element);

    let answered = false;

    // The text itself, not the marked part of the page with its white space.
    const answer = (event: ClipboardEvent): void => {
        if (event.clipboardData !== null) {
            event.clipboardData.setData('text/plain', text);
            event.preventDefault();
            answered = true;
        }
    };

    document.addEventListener('copy', answer, { once: true, capture: true });

    try {
        if (document.execCommand('copy') && answered) {
            selection?.removeAllRanges();

            return true;
        }
    } catch {
        // As when it is refused.
    } finally {
        document.removeEventListener('copy', answer, { capture: true });
    }

    return false;
}
