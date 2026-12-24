import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { copyText } from '@/lib/copyText';

const withClipboard = (clipboard: unknown): void => {
    Object.defineProperty(navigator, 'clipboard', {
        configurable: true,
        value: clipboard,
    });
};

/** A browser that copies by command: it asks the page what to copy, as a real one does. */
const withCommand = (allowed: boolean): { copied: string | null } => {
    const result: { copied: string | null } = { copied: null };

    document.execCommand = vi.fn(() => {
        if (!allowed) {
            return false;
        }

        const event = new Event('copy', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'clipboardData', {
            value: {
                setData: (_type: string, text: string) => {
                    result.copied = text;
                },
            },
        });
        document.dispatchEvent(event);

        return true;
    });

    return result;
};

describe('copyText', () => {
    let element: HTMLElement;

    beforeEach(() => {
        element = document.createElement('code');
        element.textContent = '\n  https://example.com/join/abc \n';
        document.body.append(element);
    });

    afterEach(() => {
        element.remove();
        window.getSelection()?.removeAllRanges();
        Reflect.deleteProperty(navigator, 'clipboard');
        Reflect.deleteProperty(document, 'execCommand');
    });

    const selected = () => window.getSelection()?.toString().trim() ?? '';

    it('uses the clipboard where there is one', async () => {
        const writeText = vi.fn(() => Promise.resolve());
        withClipboard({ writeText });
        const result = withCommand(true);

        expect(await copyText('abc', element)).toBe(true);
        expect(writeText).toHaveBeenCalledWith('abc');
        expect(result.copied).toBeNull();
    });

    it('copies the exact text by command without a clipboard, as over plain http', async () => {
        withClipboard(undefined);
        const result = withCommand(true);

        expect(await copyText('https://example.com/join/abc', element)).toBe(
            true,
        );
        expect(result.copied).toBe('https://example.com/join/abc');
        expect(selected()).toBe('');
    });

    it('copies by command when the clipboard refuses', async () => {
        withClipboard({ writeText: () => Promise.reject(new Error('no')) });
        const result = withCommand(true);

        expect(await copyText('abc', element)).toBe(true);
        expect(result.copied).toBe('abc');
    });

    it('leaves the text marked when nothing can copy it', async () => {
        withClipboard(undefined);
        withCommand(false);

        expect(await copyText('abc', element)).toBe(false);
        expect(selected()).toBe('https://example.com/join/abc');
    });
});
