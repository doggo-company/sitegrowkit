/**
 * ページ一覧の行（WP 利用者の検証 2026-12-05 #25）。
 *
 * ## なぜ 1 つの一覧にするか
 *
 * 以前は、同梱の見本ページ（`/` `/about` `/service` `/contact`）を上の別枠に、
 * 自分で作ったページを下の表に分けていた。見本が 4 件並んでいるのに、
 * 下の表は「ページがまだありません」と言う。WordPress の固定ページ一覧に慣れた人は、
 * **一覧の中から目当てのページを探して開く**ので、別枠の見本を自分のページと思えなかった。
 *
 * いまは自分のページと見本を**同じ表に**並べ、見本には「見本」の印を付ける。
 * 直し方（差し替える・非公開にする）は、これまでどおりサーバーが決めて行に添える。
 *
 * 画面を開かずに決まること（並び・空のときの言葉）はここで決めて、vitest で見る。
 */
import type { PageListItem } from '@/types/page';

/** 見本ページの直し方（サーバーが決める — `App\Support\SamplePages::forAdmin()`） */
export interface SampleAction {
    kind: 'link' | 'view' | 'hide' | 'show';
    label: string;
    href?: string;
    route?: string;
}

export interface SamplePage {
    key: string;
    path: string;
    title: string;
    state: 'sample' | 'hidden';
    stateLabel: string;
    note: string;
    actions: SampleAction[];
}

export type PageListRow =
    | { kind: 'page'; key: string; item: PageListItem }
    | { kind: 'sample'; key: string; sample: SamplePage };

/**
 * 表に並べる行。**自分で作ったページが先、見本が後**（見本は差し替えていく側）。
 * ゴミ箱を見ているときは見本を混ぜない（見本はゴミ箱に入らない）。
 */
export function pageListRows(
    items: PageListItem[],
    samples: SamplePage[] | undefined,
    trashed: boolean,
): PageListRow[] {
    const pages: PageListRow[] = items.map((item) => ({
        kind: 'page',
        key: `page-${item.id}`,
        item,
    }));

    if (trashed) {
        return pages;
    }

    return [
        ...pages,
        ...(samples ?? []).map(
            (sample): PageListRow => ({
                kind: 'sample',
                key: `sample-${sample.key}`,
                sample,
            }),
        ),
    ];
}

/**
 * 表が空のときの 1 行。**見本が並んでいるなら空とは言わない**（以前の食い違い）。
 * 何も出さないときは null。
 */
export function pageListEmptyMessage(
    items: PageListItem[],
    samples: SamplePage[] | undefined,
    trashed: boolean,
): string | null {
    if (trashed) {
        return items.length === 0 ? 'ゴミ箱は空です。' : null;
    }

    if (items.length > 0 || (samples ?? []).length > 0) {
        return null;
    }

    return 'ページがまだありません。「新規作成」からページを追加してください。';
}
