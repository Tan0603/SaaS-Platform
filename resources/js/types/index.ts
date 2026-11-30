import type { LucideIcon } from 'lucide-vue-next';

export interface Auth {
    user: User;
}

export interface Tenant {
    id: string;
    name: string;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    href: string;
    icon?: LucideIcon;
    isActive?: boolean;
    /** When set, the item is a dropdown group; `href` is the shared URL prefix used to highlight/open it. */
    items?: NavItem[];
}

// A type alias (not an interface) so it satisfies Inertia's PageProps index signature.
export type SharedData = {
    name: string;
    quote: { message: string; author: string };
    auth: Auth;
    tenant: Tenant | null;
    flash: { success: string | null; error: string | null };
    ziggy: {
        location: string;
        url: string;
        port: null | number;
        defaults: Record<string, unknown>;
        routes: Record<string, string>;
    };
};

export interface User {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
}

export type BreadcrumbItemType = BreadcrumbItem;
