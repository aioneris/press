/*
 * Public website data contracts. They mirror the arrays built by
 * App\Services\Website\BlockPresenter and ContentPresenter; keep both sides
 * in sync.
 */

export interface PublicImage {
    id: number;
    url: string;
    /** The picture in smaller sizes too, when it has them. */
    srcset?: string | null;
    alt: string;
    width: number | null;
    height: number | null;
}

export interface PublicFile {
    id: number;
    url: string;
    name: string;
    extension: string;
    size: string;
    is_image: boolean;
    description: string | null;
}

export interface PublicButton {
    label: string;
    url: string;
    style: 'primary' | 'secondary' | 'outline';
}

export interface PublicLink {
    label: string;
    url: string;
}

export interface SocialLink {
    network: string;
    url: string;
}

export type Weekday = 'monday' | 'tuesday' | 'wednesday' | 'thursday' | 'friday' | 'saturday' | 'sunday';

export type BillingInterval = 'monthly' | 'annually';

export interface PricingPlan {
    id: number;
    name: string;
    description: string | null;
    popular: boolean;
    contact: { label: string; url: string | null } | null;
    prices: Partial<Record<BillingInterval, { amount: number; trial_days: number | null }>>;
    features: { name: string; value: string | null; included: boolean }[];
}

export interface BlockSettings {
    /** HTML id chosen by the editor; blocks otherwise get "block-{id}". */
    anchor?: string;
    /** Space-separated CSS class names for the site's custom CSS. */
    css_class?: string;
    alignment?: 'left' | 'center' | 'right';
    background?: 'none' | 'surface' | 'muted' | 'primary' | 'secondary' | 'accent' | 'dark';
    text_color?: 'default' | 'muted' | 'primary' | 'inverse';
    padding?: 'none' | 'sm' | 'md' | 'lg' | 'xl';
    width?: 'narrow' | 'default' | 'wide' | 'full';
    visibility?: 'all' | 'desktop' | 'mobile';
}

export type EntryFieldType =
    'text' | 'rich_text' | 'number' | 'money' | 'boolean' | 'date' | 'datetime' | 'choice' | 'email' | 'url' | 'image' | 'file' | 'relationship';

/** One field of a collection entry, ready to show (App\Services\Collections\EntryFields::present). */
export interface EntryField {
    key: string;
    label: string;
    type: EntryFieldType;
    text: string | null;
    html: string | null;
    image: PublicImage | null;
    url: string | null;
    /** Of a relationship: the linked items, without an address when the visitor has nothing to open. */
    links?: { label: string; url: string | null }[];
}

export interface EntryCard {
    id: number;
    title: string;
    /** Null when the collection's entries have no pages. */
    url: string | null;
    summary: string | null;
    image: PublicImage | null;
    fields: EntryField[];
}

export interface EntryFilter {
    key: string;
    label: string;
    control: 'select' | 'number_range' | 'date_range';
    options: { value: string; label: string }[];
    value: string | null;
    min: string | null;
    max: string | null;
}

/** Search, filters, sorting and paging of a list (App\Services\Collections\EntryListings). */
export interface ListingControlsData {
    search: { value: string } | null;
    filters: EntryFilter[];
    sort: { value: string; options: { value: string; label: string }[] } | null;
}

export type ListingPagesData = { current: number; last: number } | null;

/** A measure of records (App\Services\Apps\RecordTotals). The value is null when there is nothing to measure. */
export interface Total {
    value: number | null;
    text: string;
}

/** A form for a record or entry (App\Services\Apps\AppBlocks). */
export interface AppForm {
    action: string;
    /** Null in previews, where nothing can be sent. */
    token: string | null;
    fields: AppFormField[];
    submit_label: string;
    guest: boolean;
    captcha_site_key: string | null;
}

export interface AppFormField {
    key: string;
    label: string;
    type: EntryFieldType;
    help: string | null;
    required: boolean;
    options: { value: string; label: string }[];
    multiple: boolean;
    value: string | boolean | string[] | null;
    /** The file kept now, for image and file fields. */
    file: { name: string; url: string | null } | null;
}

export interface ItemStatus {
    label: string;
    tone: 'plain' | 'good' | 'waiting';
}

export interface AppItem {
    id: number;
    title: string;
    status: ItemStatus | null;
    date: string | null;
    /** An editor's answer to the member who sent this in. */
    note: string | null;
    fields: EntryField[];
    live_url: string | null;
    lock_version: number;
    /** "closes": there is no way back for the member, so they are asked first. */
    moves: { key: string; label: string; closes: boolean }[];
    move_action: string;
    edit: AppForm | null;
    delete_action: string | null;
}

export interface BlockDataMap {
    hero: {
        variant: 'centered' | 'split' | 'background_image';
        heading: string;
        subheading: string | null;
        image: PublicImage | null;
        buttons: PublicButton[];
    };
    rich_text: { html: string };
    callout: { variant: 'note' | 'tip' | 'warning' | 'danger'; title: string | null; html: string };
    image: { image: PublicImage; caption: string | null; alignment: 'left' | 'center' | 'right' | 'wide' | 'full' };
    section: { variant: 'single' | 'two_equal' | 'two_asymmetric' | 'three'; columns: { blocks: PublicBlock[] }[] };
    gallery: {
        heading: string | null;
        columns: 2 | 3 | 4;
        lightbox: boolean;
        images: { image: PublicImage; caption: string | null }[];
    };
    image_text: {
        image: PublicImage | null;
        image_position: 'left' | 'right';
        eyebrow: string | null;
        heading: string;
        text: string | null;
        buttons: PublicButton[];
    };
    feature_grid: {
        heading: string | null;
        intro: string | null;
        columns: 2 | 3 | 4;
        items: { icon: string | null; title: string; description: string | null; link: { label: string; url: string } | null }[];
    };
    call_to_action: { variant: 'centered' | 'split'; heading: string; text: string | null; buttons: PublicButton[] };
    faq: { heading: string | null; items: { question: string; answer: string }[] };
    testimonials: {
        variant: 'grid' | 'featured';
        heading: string | null;
        items: { quote: string; name: string; position: string | null; company: string | null; image: PublicImage | null }[];
    };
    video: {
        provider: 'youtube' | 'vimeo';
        embed_url: string;
        watch_url: string;
        title: string;
        caption: string | null;
        aspect_ratio: '16:9' | '4:3' | '1:1' | '9:16';
    };
    spacer: { size: 'xs' | 'sm' | 'md' | 'lg' | 'xl'; divider: 'none' | 'line' | 'dashed' | 'dotted' };
    files: { heading: string | null; files: PublicFile[] };
    form: { heading: string | null; intro: string | null; form: PublicForm };
    reusable_section: { blocks: PublicBlock[] };
    services: {
        heading: string | null;
        intro: string | null;
        columns: 2 | 3 | 4;
        items: { icon: string | null; title: string; description: string | null; price: string | null; link: PublicLink | null }[];
    };
    team: {
        heading: string | null;
        intro: string | null;
        columns: 2 | 3 | 4;
        members: { name: string; role: string | null; bio: string | null; image: PublicImage | null; links: SocialLink[] }[];
    };
    logos: {
        variant: 'row' | 'grid';
        heading: string | null;
        grayscale: boolean;
        logos: { image: PublicImage; name: string; url: string | null }[];
    };
    stats: {
        heading: string | null;
        intro: string | null;
        animate: boolean;
        items: { value: number; decimals: number; prefix: string | null; suffix: string | null; label: string; description: string | null }[];
    };
    portfolio: {
        heading: string | null;
        intro: string | null;
        columns: 2 | 3 | 4;
        filters: boolean;
        projects: { image: PublicImage; title: string; category: string | null; description: string | null; url: string | null }[];
    };
    contact_details: {
        heading: string | null;
        intro: string | null;
        email: string | null;
        phone: string | null;
        address: string | null;
        map_url: string | null;
    };
    opening_hours: {
        heading: string | null;
        note: string | null;
        days: { day: Weekday; closed: boolean; opens: string | null; closes: string | null }[];
    };
    social_links: { variant: 'icons' | 'buttons'; heading: string | null; links: SocialLink[] };
    announcement: {
        text: string;
        tone: 'brand' | 'info' | 'success' | 'warning';
        icon: string | null;
        link: PublicLink | null;
        dismissible: boolean;
    };
    post_list: {
        variant: 'grid' | 'list';
        heading: string | null;
        intro: string | null;
        posts: PostSummary[];
        more: PublicLink | null;
    };
    collection_list: {
        variant: 'grid' | 'list';
        heading: string | null;
        intro: string | null;
        columns: 2 | 3 | 4;
        entries: EntryCard[];
        empty_text: string;
        total: number;
        filtered: boolean;
        /** Start of this list's query parameters, such as "homes_". */
        param: string;
        controls: ListingControlsData;
        pages: ListingPagesData;
    };
    entry_fields: { variant: 'details' | 'content'; heading: string | null; fields: EntryField[] };
    breadcrumbs: { items: { name: string; url: string | null }[] };
    record_form: {
        heading: string | null;
        intro: string | null;
        /** Why there is no form for this visitor, and what they can do about it. */
        notice: { text: string; link: PublicLink | null } | null;
        form: AppForm | null;
    };
    record_list: {
        variant: 'cards' | 'table';
        heading: string | null;
        intro: string | null;
        items: { id: number; title: string; url: string | null; status: ItemStatus | null; date: string | null; fields: EntryField[] }[];
        empty_text: string;
        total: number;
        filtered: boolean;
        param: string;
        controls: ListingControlsData;
        pages: ListingPagesData;
    };
    record_detail: {
        heading: string | null;
        back_url: string;
        /** Null when the address names something the visitor may not see, or that is gone. */
        item: AppItem | null;
    };
    record_numbers: { heading: string | null; intro: string | null; items: ({ label: string } & Total)[] };
    record_chart: {
        variant: 'bars' | 'line' | 'table';
        heading: string | null;
        intro: string | null;
        empty_text: string;
        /** Name of the file to download, without its extension. Null: no download. */
        download: string | null;
        /** Whether each row is a stretch of time, in order. */
        dates: boolean;
        group_label: string;
        measure_label: string;
        currency: string | null;
        /** A long label to read, and a short one for the axis. */
        rows: ({ label: string; short: string } & Total)[];
        total: { label: string } & Total;
        empty: boolean;
    };
    author: {
        heading: string | null;
        name: string;
        role: string | null;
        bio: string | null;
        image: PublicImage | null;
        link: PublicLink | null;
    };
    table_of_contents: { heading: string | null; depth: 2 | 3; headings: TocHeading[] };
    pricing_table: {
        heading: string | null;
        intro: string | null;
        interval: BillingInterval;
        intervals: BillingInterval[];
        currency: string;
        payments_available: boolean;
        checkout_url: string;
        plans: PricingPlan[];
    };
    unsupported: Record<string, never>;
}

export type BlockType = keyof BlockDataMap;

export type PublicBlock<T extends BlockType = BlockType> = {
    [K in T]: { id: string; type: K; data: BlockDataMap[K]; settings: BlockSettings };
}[T];

export type PageTemplate = 'default' | 'landing' | 'full_width' | 'narrow' | 'sidebar' | 'blank' | 'docs';

export interface PublicPage {
    id: number;
    title: string;
    url: string;
    template: PageTemplate;
    show_header: boolean;
    show_footer: boolean;
    featured_image: PublicImage | null;
    blocks: PublicBlock[];
    /** Headings for the Documentation layout's "On this page" list. */
    toc?: TocHeading[];
    css_id: string;
    css_class: string | null;
}

export interface PublicTerm {
    name: string;
    slug: string;
    url: string;
}

export interface PostSummary {
    id: number;
    title: string;
    slug: string;
    url: string;
    excerpt: string | null;
    featured: boolean;
    featured_image: PublicImage | null;
    reading_time_minutes: number;
    published_at: string | null;
    updated_at: string | null;
    author: { name: string } | null;
    categories: PublicTerm[];
    tags: PublicTerm[];
}

export interface TocHeading {
    id: string;
    text: string;
    level: number;
}

export interface PublicComment {
    id: number;
    author: string;
    initials: string;
    /** Written by the post's author. */
    is_author: boolean;
    body: string;
    at: string;
    /** Waiting for approval: only its writer sees it. */
    pending: boolean;
    mine: boolean;
    can_delete: boolean;
    replies?: PublicComment[];
}

export interface PostComments {
    items: PublicComment[];
    count: number;
    can_comment: boolean;
    signed_in: boolean;
    needs_approval: boolean;
    action: string;
    token: string | null;
    max_length: number;
    login_url: string | null;
}

export interface PublicPost extends PostSummary {
    blocks: PublicBlock[];
    toc: TocHeading[];
    css_id: string;
    css_class: string | null;
}

export interface PostPage {
    data: PostSummary[];
    current_page: number;
    last_page: number;
    total: number;
    prev_url: string | null;
    next_url: string | null;
}

/* Website forms (App\Services\Website\BlockPresenter::form). */

export interface PublicFormField {
    key: string;
    type: 'text' | 'email' | 'tel' | 'textarea' | 'select' | 'checkbox' | 'consent';
    label: string;
    required: boolean;
    placeholder: string | null;
    help: string | null;
    options: string[];
    max_length: number | null;
}

export interface PublicForm {
    id: number;
    kind: 'contact' | 'enquiry' | 'newsletter';
    action: string;
    fields: PublicFormField[];
    submit_label: string;
    token: string;
    captcha_site_key: string | null;
}

/* Site search (App\Http\Controllers\Website\SearchController). */

export interface SearchHit {
    id: string;
    type: string;
    title: string;
    url: string;
    snippet: string | null;
    published_at: string | null;
}

export interface SearchPage {
    data: SearchHit[];
    current_page: number;
    last_page: number;
    total: number;
    prev_url: string | null;
    next_url: string | null;
}

export interface BlogArchive {
    kind: 'index' | 'category' | 'tag';
    title: string;
    description: string | null;
    featured: PostSummary[];
}

/* Website design: header, footer and menus (App\Services\Design\Navigation). */

export interface NavLink {
    label: string;
    /** Empty for a parent whose own destination is gone: it only groups its children. */
    url: string;
    new_tab: boolean;
    children?: NavLink[];
}

export interface SiteCta {
    label: string;
    url: string;
}

export interface SiteHeader {
    layout: 'logo_left' | 'centered' | 'split' | 'minimal';
    sticky: boolean;
    menu: NavLink[];
    announcement: { text: string; link: SiteCta | null } | null;
    primary_cta: SiteCta | null;
    secondary_cta: SiteCta | null;
    show_login: boolean;
    show_register: boolean;
    show_theme_toggle: boolean;
    show_search: boolean;
    mobile_navigation: 'dropdown' | 'fullscreen';
}

export interface SiteFooter {
    columns: { heading: string | null; items: NavLink[] }[];
    show_logo: boolean;
    description: string | null;
    contact: { email?: string; phone?: string; address?: string };
    social: { network: string; url: string }[];
    copyright: string | null;
    legal: NavLink[];
    show_powered_by: boolean;
    /** Where to get the source code of this website's software; null hides the link. */
    source_url: string | null;
}

export interface SiteDesign {
    header: SiteHeader;
    footer: SiteFooter;
    /** The Documentation layout's sidebar (empty when no menu is chosen). */
    docs?: { menu: NavLink[] };
}

/** Shown while a visitor previews an unpublished website design. */
export interface DesignPreviewBanner {
    label: string;
    mode: 'draft' | 'link';
    /** The previewed design is the published one, so there is nothing to announce. */
    live: boolean;
    exit_url: string;
}
