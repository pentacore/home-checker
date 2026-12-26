import { router, usePage } from '@inertiajs/vue3';

/** Set by the server (`App\Auth\SignInMark`), with another value for every sign-in and sign-out. */
const MARK_COOKIE = 'sign_in_mark';

/** Tells the server that a page is asked for by Back and not by the person (`App\Http\Middleware\SendSignInMark`). */
const ASKED_AGAIN_COOKIE = 'asked_again';

/** How long nothing is shown before the person is offered to load the page again. */
const PATIENCE_MS = 3000;

/** Whether a page with this mark is of the sign-in this browser has now. All tabs share the cookie. */
export function isCurrent(mark: unknown): boolean {
    return document.cookie
        .split('; ')
        .includes(`${MARK_COOKIE}=${String(mark)}`);
}

/**
 * Whether somebody has signed in or out since a page with this mark was made. The answer to either gives the browser another
 * mark, so one that has only lost its mark still has the sign-in it had. It may be the same person: every sign-in by hand has a
 * mark of its own, and from here nobody can tell. A page that is to be drawn asks `isCurrent`.
 */
export const isOfAnother = (mark: unknown): boolean =>
    !isCurrent(mark) &&
    document.cookie
        .split('; ')
        .some((cookie) => cookie.startsWith(`${MARK_COOKIE}=`));

/** The mark of the document as the server sent it, which is what Inertia starts with. */
const documentMark = (): unknown =>
    document.querySelector<HTMLMetaElement>('meta[name="sign-in-mark"]')
        ?.content;

/**
 * The mark of the page that is on the screen. Always read from Inertia: no one event tells of every change of the page. A
 * reload of some props keeps the mark, as the rest of the page is still of the sign-in it was made for.
 */
export const drawnMark = (): unknown =>
    usePage().props?.signInMark ?? documentMark();

/** A sign-in that was remembered, and what has become of it since. */
export type RememberedSignIn = {
    /** Whether it is still the one this browser has. */
    isSame: () => boolean;
    /** Whether its page is still on the screen, also when the browser has another sign-in by now. */
    isDrawn: () => boolean;
};

/**
 * Remembers the sign-in of the page that is on the screen. Whatever waits before it sends, tells or reads something asks after
 * the wait: a sign-out and a sign-in are visits in the same document, and the browser would send it as the next person.
 *
 * Nothing is sent or read unless it `isSame`. When it is not, but its page `isDrawn`, somebody signed in in another window,
 * often the same person: they are looking at what they typed, and are told. Only the page of the next sign-in is told nothing.
 */
export function rememberSignIn(): RememberedSignIn {
    const mark = drawnMark();

    return {
        isSame: () => !isOfAnother(mark),
        isDrawn: () => drawnMark() === mark,
    };
}

/** The mark of the page Inertia keeps in a history entry, from which it would draw it. */
const keptMark = (state: unknown): unknown =>
    (state as { page?: { props?: { signInMark?: unknown } } } | null)?.page
        ?.props?.signInMark;

let patience: number | undefined;
let offer: HTMLElement | undefined;
let asking = false;
const leaving = new Set<() => void>();

/**
 * Runs before a page is asked for again because of the sign-in. What is left of someone who has signed out must be dropped
 * then, as nothing of it may hold the page back.
 */
export function whenPageMustGo(callback: () => void): void {
    leaving.add(callback);
}

/** Unlike `visibility`, opacity leaves the focus where it is. */
function hide(hidden: boolean): void {
    document.body.style.opacity = hidden ? '0' : '';
}

function stopAsking(): void {
    window.clearTimeout(patience);
    offer?.remove();
    offer = undefined;
    asking = false;
    document.body.inert = false;
    hide(false);
}

/** A way on when the answer does not come: it was stopped, or there is no connection. It stands beside the hidden body. */
function offerToLoadAgain(): void {
    offer = document
        .querySelector<HTMLTemplateElement>('#load-again')
        ?.content.firstElementChild?.cloneNode(true) as HTMLElement | undefined;

    if (offer) {
        offer.querySelector('button')?.addEventListener('click', askServer);
        document.documentElement.append(offer);
    }
}

/** Shows nothing until the server has answered with the page of whoever is signed in now, or the sign-in page. */
function askServer(): void {
    stopAsking();
    asking = true;
    document.body.inert = true;
    hide(true);
    patience = window.setTimeout(offerToLoadAgain, PATIENCE_MS);
    document.cookie = `${ASKED_AGAIN_COOKIE}=1; path=/; max-age=60; samesite=lax`;
    leaving.forEach((callback) => callback());
    window.location.reload();
}

/**
 * Keeps the pages of someone who has signed out from being drawn. The browser keeps them in its history, where Inertia
 * redraws them from without asking the server, in its cache and in tabs left open. Each page carries the mark of the
 * sign-in it was made for, and one with another mark than the browser has now is asked for again.
 *
 * Inertia's own way, encrypted history, needs a secure context, and a server at home is often plain http.
 *
 * Call it before Inertia starts, and wait for it: it never resolves when the page is being asked for again.
 */
export async function keepSignedOutPagesAway(): Promise<void> {
    let started = false;

    // Registered before Inertia's own listener, so it can keep the event from it.
    window.addEventListener(
        'popstate',
        (event) => {
            const hasPage = Boolean(event.state?.page);

            // An entry without a page, that of a link within the page say, leaves the one on the screen.
            if (
                !started ||
                !isCurrent(hasPage ? keptMark(event.state) : drawnMark())
            ) {
                event.stopImmediatePropagation();
                askServer();
            } else if (asking && !hasPage) {
                stopAsking();
            }
        },
        { capture: true },
    );

    // The back-forward cache keeps a page as it was left and may show it before `pageshow`: leave it hidden.
    window.addEventListener('pagehide', (event) => {
        if (event.persisted) {
            hide(true);
        }
    });
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) {
            return;
        }

        if (!asking && isCurrent(drawnMark())) {
            hide(false);
        } else {
            askServer();
        }
    });

    // A tab left open while the person signed out in another.
    document.addEventListener('visibilitychange', () => {
        if (
            document.visibilityState === 'visible' &&
            !asking &&
            !isCurrent(drawnMark())
        ) {
            askServer();
        }
    });

    // Together these follow every page that is drawn, from the server and from the history.
    let prefetchedFor = documentMark();
    const follow = (): void => {
        const mark = drawnMark();

        if (mark !== prefetchedFor) {
            // What was fetched ahead was for the one before.
            router.flushAll();
            prefetchedFor = mark;
        }

        // Forward, say, to a page that may be shown, which ends the loading of the other one. It is drawn by now.
        if (asking && isCurrent(mark)) {
            stopAsking();
        }
    };
    router.on('navigate', follow);
    router.on('success', follow);

    // On Back to an earlier document, both it (from the browser's cache) and its history entry may be of someone else. A
    // reload has just come from the server and Inertia draws that, so it is never repeated, also where cookies are off.
    const [navigation] = performance.getEntriesByType(
        'navigation',
    ) as PerformanceNavigationTiming[];
    const kept = window.history.state?.page
        ? keptMark(window.history.state)
        : documentMark();

    if (
        navigation?.type !== 'reload' &&
        !(isCurrent(documentMark()) && isCurrent(kept))
    ) {
        askServer();
        await new Promise(() => {});
    }

    started = true;
}
