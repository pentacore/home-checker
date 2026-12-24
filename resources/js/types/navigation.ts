import type { InertiaLinkProps } from '@inertiajs/vue3';
import type { LucideIcon } from '@lucide/vue';

export type BreadcrumbItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
};

export type NavItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon;
    isActive?: boolean;
    /** The item is active on every page under this path, not just on its own. */
    matchPrefix?: string;
};

export type NavSection = {
    /** A section without a title is shown without a heading. */
    title: string | null;
    items: NavItem[];
};
