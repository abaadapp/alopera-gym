/**
 * The official website's content, shared by the public pages and «إدارة الموقع».
 *
 * Two shapes:
 * - SiteDoc / SectionDoc: what the owner edits and the server stores (draft, published, revisions). Plain text and
 *   typed fields only: no HTML. Images are ids into the club's media library; links are tokens (see href below).
 * - SitePage / RenderedSection: what a visitor's page receives, built on the server from a SiteDoc. Images arrive
 *   resolved with their size, links resolved to real addresses, and the dynamic sections carry the system's data
 *   (plans, trainers, timetable, products, posts) in `feed`.
 *
 * The server (App\Modules\Website\Content\SectionTypes) is the source of truth for the section types and fields;
 * the editor renders its forms from the schema it sends, so a new section type needs no new form code.
 */

/**
 * A link target as stored: '' (no link), '@plans' | '@programs' | '@schedule' | '@trainers' | '@news' | '@contact'
 * | '@join' | '@shop' | '@portal' | '@home' (a page of the site), '#<section id>' (a section of the home page),
 * 'https://…' | 'http://…' | 'tel:…' | 'mailto:…'. Anything else is refused by the server.
 */
export type Href = string;

export type ImageFit = 'auto' | 'contain' | 'cover';

/** An image as stored in a section: a media library id and how to show it. */
export interface ImageRef {
    id: number | null;
    fit: ImageFit;
}

export interface ButtonDoc {
    label: string;
    href: Href;
}

export type Tone = 'auto' | 'white' | 'beige' | 'dark';

export interface SectionDoc {
    /** Stable, also the anchor (#id) on the home page: [a-z0-9-]{1,40}. */
    id: string;
    type: string;
    visible: boolean;
    tone: Tone;
    /** Field values by key, as described by the type's schema. List items carry their own `id`. */
    data: Record<string, unknown>;
}

/** The inner pages whose title and line under it the owner writes (app/Modules/Website/Content/SitePages). */
export type PageKey = 'plans' | 'programs' | 'schedule' | 'trainers' | 'news' | 'contact' | 'join' | 'shop' | 'privacy' | 'terms';
export interface PageText {
    title: string;
    subtitle: string;
    /** Only on the plans page: the personal training part. */
    pt_title?: string;
    pt_subtitle?: string;
    /** Only in the editor, for the legal pages (privacy, terms): the page's text (visitors get it on its own page). */
    body?: string;
}

export interface SiteDoc {
    v: 1;
    pages: Record<PageKey, PageText>;
    theme: { accent: string; ink: string; surface: string };
    announcement: string;
    header: { links: { id: string; label: string; href: Href }[]; cta: ButtonDoc; show_login: boolean };
    footer: { line: string; links: { id: string; label: string; href: Href }[]; show_hours: boolean; show_social: boolean };
    contact: {
        phone: string;
        whatsapp: string;
        email: string;
        address: string;
        map_url: string;
        hours: { id: string; days: string; hours: string }[];
        social: { instagram: string; x: string; tiktok: string; snapchat: string; facebook: string; youtube: string };
    };
    seo: { title: string; description: string };
    sections: SectionDoc[];
    /**
     * The English words of the same site (lib/site-words): the texts above by section and list item id. What is not
     * written in English shows the site's own English for a standard phrase, else the Arabic.
     */
    en?: Record<string, unknown>;
    /** The Urdu words (#280), written once for the owner; kept as they come back. */
    ur?: Record<string, unknown>;
}

/* ---------- Schema (sent by the server to the editor) ---------- */

export type FieldType = 'text' | 'textarea' | 'link' | 'href' | 'image' | 'toggle' | 'select' | 'number' | 'color' | 'video' | 'list';

export interface FieldSchema {
    key: string;
    type: FieldType;
    label: string;
    help?: string;
    placeholder?: string;
    max?: number;
    min?: number;
    rows?: number;
    options?: { value: string; label: string }[];
    /** For 'list': the item fields, the most items, and what one item is called («صورة», «سؤال»…). */
    fields?: FieldSchema[];
    item?: string;
    /** For 'image': where it is used, so the editor can explain the automatic layout. */
    usage?: 'background' | 'side' | 'gallery' | 'card' | 'portrait';
}

export interface SectionTypeSchema {
    type: string;
    label: string;
    description: string;
    /** 'content' (the owner writes it) or 'system' (filled from the gym system's data). */
    group: 'content' | 'system';
    /** Where the data of a 'system' section comes from, in words. */
    source?: string;
    fields: FieldSchema[];
    defaults: Record<string, unknown>;
    tone: Exclude<Tone, 'auto'>;
}

/* ---------- Rendered page (public site and preview) ---------- */

export interface ImageData {
    url: string;
    width: number | null;
    height: number | null;
    orientation: 'landscape' | 'portrait' | 'square' | null;
    alt: string;
    fit: ImageFit;
}

export interface LinkData {
    label: string;
    href: string;
    external: boolean;
}

export interface PlanFeed {
    id: number;
    name: string;
    description: string | null;
    price: string;
    signup_fee: string | null;
    duration_label: string;
    type_label: string;
    features: string[] | null;
    is_featured: boolean;
    /** What a sale of it gives (the owner's «صلاحيات الباقة»); absent in an old cached feed, which then says nothing. */
    allows_gym?: boolean;
    allows_classes?: boolean;
    sessions_limit?: number | null;
    join_url: string;
    /** «إهداء هذه الباقة» (#192): the gift page, only on a plan the club offers as a gift. */
    gift_url?: string | null;
    /** An offer's last day (YYYY-MM-DD), when it has one. */
    offer_starts_on?: string | null;
    offer_ends_on?: string | null;
    /** The programs it books (the plans page). */
    programs?: string[];
}

/** A training or nutrition package on the website's price list (SiteCatalogue::package). */
export interface PackageFeed {
    id: number;
    service: 'training' | 'nutrition';
    name: string;
    description: string | null;
    /** What it includes, in the page's language. */
    features: string[];
    price: string;
    /** 0: no follow-up sessions (a consultation, files only). */
    sessions_count: number;
    session_minutes: number;
    validity_days: number | null;
    validity_months: number | null;
    /** Its length in the page's language; null when it does not expire. */
    duration_label: string | null;
    /** The WhatsApp group with the nutritionists for the subscription (the owner's switch). */
    whatsapp_group: boolean;
    /** A gift link, when package gifts are sold (GiftLinks::buyPackage); none yet. */
    gift_url?: string | null;
    /** The sign-up page with this package chosen: nutrition packages, bought with no gym membership (2026-12-15). */
    join_url?: string | null;
}

/** One group of the price list, in the server's order; a group is sent only with items. */
/** `total`: everything the group sells, also what the home section's «أقصى عدد» left off (absent on older feeds). */
export type CatalogueGroup =
    | { key: string; kind: 'plans'; title: string; total?: number; items: PlanFeed[] }
    | { key: string; kind: 'packages'; title: string; total?: number; items: PackageFeed[] };

export interface TrainerFeed {
    id: number;
    /** trainer | nutritionist (Trainer::ROLES); absent on older feeds, read as trainer. */
    role?: string;
    name: string;
    /** The job title the owner wrote in the panel, shown under the name. */
    title?: string | null;
    bio: string | null;
    specialties: string[] | null;
    color?: string | null;
    photo_url: string | null;
}

/** One group of the team section: trainers or nutritionists, with the heading from the section. */
export interface TeamGroupFeed {
    role: string;
    label: string;
    trainers: TrainerFeed[];
}

export interface ProgramFeed {
    id: number;
    name: string;
    description: string | null;
    category: string | null;
    level: string | null;
    duration_minutes: number | null;
    image_url: string | null;
}

export interface SessionFeed {
    id: number;
    program: string | null;
    trainer: string | null;
    date: string;
    time: string;
    end_time: string;
    duration_minutes: number;
    spots_left: number | null;
    full: boolean;
}

export interface ProductFeed {
    id: number;
    name: string;
    price: string;
    category: string | null;
    image_url: string | null;
    in_stock: boolean;
    url: string;
}

export interface PostFeed {
    id: number;
    type: 'news' | 'offer';
    title: string;
    excerpt: string | null;
    image_url: string | null;
    published_at: string | null;
    ends_on: string | null;
    url: string;
}

export interface RenderedSection {
    id: string;
    type: string;
    /** Resolved: 'auto' becomes the type's own tone. */
    tone: Exclude<Tone, 'auto'>;
    /** The section's fields with images as ImageData|null, links as LinkData|null, lists of objects as arrays. */
    data: Record<string, any>;
    /**
     * System data for the dynamic types:
     * programs → { programs: ProgramFeed[], all_url }
     * schedule → { days: { date, label, sessions: SessionFeed[] }[], booking_url, schedule_url }
     * trainers → { groups: TeamGroupFeed[], trainers: TrainerFeed[] (every group, in order), all_url }
     * plans → { groups: CatalogueGroup[], plans: PlanFeed[] (the groups' plans in one list), all_url, contact_url, currency }
     * products → { products: ProductFeed[], shop_url, currency }
     * posts → { posts: PostFeed[], all_url }
     * hero → { next_class: { name, date, time } | null }
     * join → { plans: PlanFeed[], join_url, currency }
     * contact → { send_url } (the contact form posts to the site's existing form)
     * video → { embed_url } (youtube-nocookie / player.vimeo, built by the server)
     */
    feed?: Record<string, any>;
}

export interface SiteChrome {
    theme: { accent: string; ink: string; surface: string };
    announcement: string | null;
    header: { links: LinkData[]; cta: LinkData | null; show_login: boolean };
    footer: { line: string | null; links: LinkData[]; show_hours: boolean; show_social: boolean };
    home_url: string;
    /** True on «معاينة»: the page shows the saved draft to the club's staff only. */
    preview: boolean;
    /** Each inner page's title and line under it, as the owner wrote them. */
    pages: Record<PageKey, PageText>;
    /** The featured plan's tag from the plans section («باقة مميزة» by default). */
    featured_label?: string | null;
    /** The team groups' headings from the team section, by role (trainer, nutritionist). */
    team_labels?: Record<string, string>;
}

export interface SitePage {
    sections: RenderedSection[];
}

/* ---------- «إدارة الموقع» (Website/Builder page) ---------- */

export interface MediaItem {
    id: number;
    url: string;
    title: string | null;
    alt: string | null;
    width: number | null;
    height: number | null;
    orientation: 'landscape' | 'portrait' | 'square' | null;
    /** Bytes of the stored (optimised) file. */
    size: number;
    mime: string | null;
    /** Where the image is used, in words («المسودة: معرض صور»، «المنشور: الواجهة الرئيسية»). Empty = free to delete. */
    used_in: string[];
    /** The light copy for the grid (an older image: the image itself). */
    thumb_url?: string;
    /** The original was kept as uploaded (images added before were not). */
    has_original?: boolean;
    /** Download of the original (the panel only). */
    download_url?: string;
}

export interface RevisionItem {
    id: number;
    number: number;
    note: string | null;
    published_at: string;
    published_by: string | null;
}

export interface BuilderStatus {
    /** The saved draft differs from what visitors see. */
    has_unpublished: boolean;
    /** Nothing has been published yet: visitors see the starting design built from the club's data. */
    never_published: boolean;
    published_at: string | null;
    published_by: string | null;
    draft_saved_at: string | null;
    draft_saved_by: string | null;
}

export interface BuilderProps {
    doc: SiteDoc;
    /** The draft's version; sent back on save/publish/discard so two windows cannot overwrite each other. */
    version: number;
    status: BuilderStatus;
    schema: SectionTypeSchema[];
    /** The inner pages and their editable lines, for «الصفحات الداخلية». */
    pageFields: { key: PageKey; label: string; fields: FieldSchema[] }[];
    /** Sections of the saved draft fed by the gym system that show nothing now (no plans yet…): id => why. */
    waiting: Record<string, string>;
    media: MediaItem[];
    revisions: RevisionItem[];
    /** Pages of the site a link can open: [{ value: '@plans', label: 'صفحة الباقات' }, …]. */
    targets: { value: string; label: string }[];
    siteUrl: string;
    previewUrl: string;
    limits: { max_image_kb: number; types: string[]; direct?: boolean; max_request_kb?: number; optimize?: import('@/lib/image-prep').OptimizePlan | null };
    unread: number;
    prices?: { plans: import('@/Components/SiteBuilder/PricesModal').PriceRow[]; packages: import('@/Components/SiteBuilder/PricesModal').PriceRow[] } | null;
    /** The site's own English for its standard phrases (default headings, buttons): Arabic => English. */
    englishDefaults: Record<string, string>;
    /** The English site's address. */
    siteUrlEn: string;
}
