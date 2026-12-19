import { LucideIcon } from 'lucide-react';

export interface Auth {
    user: User;
    can_access_admin: boolean;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
}

export type SocialProvider = 'google' | 'github';

export interface Features {
    registration: boolean;
    magic_link: boolean;
    password_login: boolean;
    registration_approval: boolean;
    social_providers: SocialProvider[];
    billing: boolean;
    blog: boolean;
    newsletter: boolean;
    contact_forms: boolean;
    comments: boolean;
    public_search: boolean;
    dark_mode: boolean;
}

export interface SharedData {
    name: string;
    status?: string | null;
    error?: string | null;
    /** Set while maintenance mode is on: shown as a bar at the top of every page. */
    maintenanceMessage?: string | null;
    /** The website form just sent, with its thank-you message. */
    formSubmitted?: { form: number; message: string } | null;
    /** What just happened in the website's app, and the block to say it in (null: at the edge of the window). */
    appNotice?: { block: string | null; message: string } | null;
    /** Messages in the member's account not read yet. */
    unreadMessages?: number;
    features: Features;
    quote: { message: string; author: string };
    auth: Auth;
    modules: {
        billing: {
            enabled: boolean;
            navigation: {
                enabled: boolean;
                show_pricing: boolean;
                show_subscriptions: boolean;
            };
        };
    };
    site: {
        name: string;
        url: string;
        description: string;
        logo: string;
        /** Optional logo for dark mode; the normal logo is used when null. */
        logo_dark?: string | null;
        favicon: string;
        timezone: string;
        locale: string;
        language: string;
    };
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown; // This allows for additional properties...
}
