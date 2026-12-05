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
    /**
     * 押すと状態が変わる項目だけ `post` にする（WP 一周 2026-09-03）。
     * 既定は link のまま。**GET で書き込ませない**ため、method を持たない項目は今までどおり。
     */
    method?: 'post';
    /** まだ使えるようになっていない案内。薄く出して、並んでいる本物と見分けられるようにする */
    muted?: boolean;
    /**
     * 目を引かせたい数（WP 一周 10 周目 2026-09-04）。
     * **0 のときは出さない** — 鳴りっぱなしの印は、そのうち見られなくなる。
     */
    badge?: number;
    /**
     * 名前の横に小さく添える、WordPress での呼び名（WP 利用者の検証 2026-12-05 #25）。
     * 「ニュース」「実績」のような投稿タイプに「投稿」と添えて、WP の「投稿」から辿れるようにする。
     */
    hint?: string;
};
