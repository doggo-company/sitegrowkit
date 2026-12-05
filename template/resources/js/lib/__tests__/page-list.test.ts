import { describe, expect, it } from 'vitest';
import { pageListEmptyMessage, pageListRows } from '@/lib/page-list';
import type { SamplePage } from '@/lib/page-list';
import type { PageListItem } from '@/types/page';

const own: PageListItem = {
    id: 1,
    slug: 'guide',
    title: 'ご利用案内',
    status: 'draft',
    statusLabel: '下書き',
    publishState: 'draft',
    managedBy: 'document',
    publishedVersionId: null,
    publishedAt: null,
    publishedAtLocal: null,
    updatedAt: '2026-12-05T13:48:00',
};

const about: SamplePage = {
    key: 'about',
    path: '/about',
    title: '私たちについて',
    state: 'sample',
    stateLabel: '見本を公開中',
    note: '',
    actions: [],
};

describe('ページ一覧は、自分のページと見本を 1 つの表に並べる（#25）', () => {
    it('自分のページが先、見本が後で、同じ一覧に入る', () => {
        const rows = pageListRows([own], [about], false);

        expect(rows.map((row) => row.kind)).toEqual(['page', 'sample']);
        expect(rows.map((row) => row.key)).toEqual(['page-1', 'sample-about']);
    });

    it('自分のページが 0 件でも、見本は表の行として出る', () => {
        expect(pageListRows([], [about], false).map((row) => row.kind)).toEqual(['sample']);
    });

    it('ゴミ箱には見本を混ぜない', () => {
        expect(pageListRows([own], [about], true).map((row) => row.kind)).toEqual(['page']);
    });
});

describe('表が空のときの言葉', () => {
    it('見本が並んでいるなら「ページがまだありません」と言わない', () => {
        // 以前は見本が 4 件並ぶ下で、表が「ページがまだありません」と言っていた
        expect(pageListEmptyMessage([], [about], false)).toBeNull();
    });

    it('見本も自分のページも無いときだけ、新規作成へ案内する', () => {
        expect(pageListEmptyMessage([], [], false)).toContain('新規作成');
        expect(pageListEmptyMessage([], undefined, false)).toContain('新規作成');
    });

    it('ゴミ箱が空なら、そう言う', () => {
        expect(pageListEmptyMessage([], [about], true)).toBe('ゴミ箱は空です。');
        expect(pageListEmptyMessage([own], [], true)).toBeNull();
    });
});
