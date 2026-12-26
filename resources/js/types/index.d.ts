import type { Config, RouteParams } from 'ziggy-js';

export interface StaffUser {
    id: number;
    name: string;
    email: string;
    role: string | null;
    role_key: string | null;
    /** Her own employee file, when the account is linked to one («دوامي»). */
    employee_id: number | null;
}

/** The branch the panel shows: the current one (null = all), whether the user is tied to it, the choices. */
export interface BranchState {
    current: { id: number; name: string } | null;
    locked: boolean;
    options: { id: number; name: string }[];
    /** More than one open branch in the club. */
    multi: boolean;
}

/** One notification of the bell / the notifications page (App\Http\Controllers\Club\NotificationController::row). */
export interface StaffNotification {
    id: number;
    kind: 'document' | 'order' | 'payment' | 'membership' | 'integration' | 'contact' | 'inbox' | 'ledger' | 'payroll' | 'supplier' | 'backup' | 'class' | 'shift' | 'expense' | 'asset';
    kind_label: string;
    text: string;
    read: boolean;
    time: string;
    at: string;
}

export interface TenantInfo {
    id: number;
    name: string;
    slug: string;
    site_url?: string;
    logo_url: string | null;
    primary_color: string;
    secondary_color: string;
    currency: string;
    phone: string | null;
    takes_cash: boolean;
}

export interface BackupAlert {
    kind: 'incomplete' | 'stale' | 'none' | 'unreadable';
    last_sound_at: string | null;
    hours: number | null;
    missing_attachments: number | null;
    message: string;
}

export interface SharedProps {
    appName: string;
    staffLoginUrl?: string;
    locale: string;
    dir: 'rtl' | 'ltr';
    /** quick_login (TEMPORARY, #282): for the owner, whether this browser shows the one-tap sign-in buttons; null for others. */
    auth: { user: StaffUser; permissions: string[]; branch: BranchState | null; quick_login?: boolean | null } | null;
    tenant: TenantInfo | null;
    /** Optional modules switched on for this installation (config gym.modules). */
    modules: { sales: boolean; inventory: boolean };
    /** Upload limits in KB: one image, and one request (what the server accepts at once). */
    media?: { max_image_kb: number; max_request_kb: number; direct?: boolean; optimize?: import('@/lib/image-prep').OptimizePlan | null };
    /** nutrition: «تغذيتي» shows in her portal (#290); training: «برنامجي التدريبي», once she has or had a training package. */
    member: { id: number; name: string; member_no: string; nutrition?: boolean; training?: boolean } | null;
    /** The club panel's bell; null outside the club panel. */
    notifications: { unread: number; items: StaffNotification[] } | null;
    /** Backups that cannot be relied on (App\Core\Backup\BackupHealth), for whoever manages them; null otherwise. */
    backupAlert?: BackupAlert | null;
    flash: { success: string | null; error: string | null; warning?: string | null; token: string | null; password?: string | null; webhook_token?: string | null; id: string | null };
    errors: Record<string, string>;
    [key: string]: unknown;
}

export interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: { url: string | null; label: string; active: boolean }[];
}

export interface Option {
    id: number;
    name: string;
}

declare global {
    function route(name?: string, params?: RouteParams<string> | unknown, absolute?: boolean, config?: Config): string & {
        current: (name?: string, params?: unknown) => boolean;
    };
}
