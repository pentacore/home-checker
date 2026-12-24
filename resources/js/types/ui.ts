import type { MemberEvent } from '@/typefinder/enums';

export type Appearance = 'light' | 'dark' | 'system';
export type ResolvedAppearance = 'light' | 'dark';

export type AppVariant = 'header' | 'sidebar';

export type FlashToast = {
    type: 'success' | 'info' | 'warning' | 'error';
    message: string;
};

/** What someone did to the account of the signed-in person, as HandleInertiaRequests shares it. */
export type PageNotice = {
    id: number;
    kind: MemberEvent;
    /** Who did it; null when they are gone. */
    by: string | null;
    created_at: string;
};
