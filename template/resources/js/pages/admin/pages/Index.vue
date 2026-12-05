<script setup lang="ts">
/**
 * ページの一覧（Phase 9.3B / #19・SPEC §V.2-(1)）。
 *
 * 通常の一覧とゴミ箱は **別の一覧**として切り替える（混ぜて見せない）。
 * 状態は色だけでなく必ず文字で示す。
 */
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { pageListEmptyMessage, pageListRows } from '@/lib/page-list';
import type { SampleAction, SamplePage } from '@/lib/page-list';
import type { PageListItem, PagePublishState } from '@/types/page';
import { useAdminCapability } from '@/composables/useAdminCapability';

/*
 * 同梱の見本ページ（UX 一周 2026-09-27）。
 *
 * 公開前チェックが「見本のまま公開されています。消してください」と言う
 * `/` `/about` `/service` `/contact` はページではないので、**この一覧に出ず、
 * 直す場所が分からなかった。**直し方（サーバーが決める）ごと並べる。
 *
 * 以前は上の別枠に並べていたが、WordPress の人は一覧の中から目当てのページを探すので、
 * 自分のページと同じ表に「見本」の印を付けて並べる（WP 利用者の検証 2026-12-05 #25）。
 */

const canWrite = useAdminCapability('content.write');

const props = defineProps<{
    items: PageListItem[];
    /** ゴミ箱の一覧を見ているか */
    trashed: boolean;
    samples?: SamplePage[];
    /** 非公開にする／戻すを押せるか（サイト設定を触れる人だけ） */
    canManageSamples?: boolean;
}>();

/** 送っている最中か（UX 一周 7 周目 R7-2: ダブルクリックで 2 回送り、500 の画面が出た） */
const sendingSample = ref(false);

function toggleSample(action: SampleAction) {
    if (!action.route || sendingSample.value) {
        return;
    }

    sendingSample.value = true;
    router.post(
        `/admin/sample-pages/${action.route}/${action.kind}`,
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                sendingSample.value = false;
            },
        },
    );
}

type BadgeVariant = 'default' | 'outline' | 'destructive' | 'secondary';

// 予約中は「公開中」と同じ色にしない（status は published でも、まだ出ていない）
const statusVariants: Record<PagePublishState, BadgeVariant> = {
    published: 'default',
    scheduled: 'outline',
    draft: 'secondary',
    trashed: 'outline',
};

const statusVariant = (state: PagePublishState): BadgeVariant =>
    statusVariants[state] ?? 'outline';

function show(trashed: boolean) {
    router.get('/admin/pages', trashed ? { trashed: 1 } : {}, {
        preserveState: true,
    });
}

function restore(item: PageListItem) {
    router.post(
        `/admin/pages/${item.id}/restore`,
        {},
        { preserveScroll: true },
    );
}

const formatDate = (value: string | null): string =>
    value === null ? '—' : value.replace('T', ' ').slice(0, 16);

const heading = () => (props.trashed ? 'ゴミ箱のページ' : 'ページ');

const rows = computed(() =>
    pageListRows(props.items, props.samples, props.trashed),
);
const emptyMessage = computed(() =>
    pageListEmptyMessage(props.items, props.samples, props.trashed),
);
const sampleCount = computed(() =>
    props.trashed ? 0 : (props.samples ?? []).length,
);

/** 見本の直し方のうち、押すと状態が変わるもの（非公開にする／戻す） */
const isToggle = (action: SampleAction): boolean =>
    action.kind === 'hide' || action.kind === 'show';

const needsManager = (sample: SamplePage): boolean =>
    !props.canManageSamples && sample.actions.some(isToggle);
</script>

<template>
    <Head :title="heading()" />

    <div class="flex flex-col gap-4 p-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-xl font-semibold">{{ heading() }}</h1>
            <Button v-if="!trashed && canWrite" as-child>
                <Link href="/admin/pages/create" prefetch>新規作成</Link>
            </Button>
        </div>

        <div class="flex flex-wrap gap-2">
            <Button
                :variant="trashed ? 'outline' : 'default'"
                size="sm"
                data-testid="pages-filter-active"
                @click="show(false)"
            >
                公開中・下書き
            </Button>
            <Button
                :variant="trashed ? 'default' : 'outline'"
                size="sm"
                data-testid="pages-filter-trashed"
                @click="show(true)"
            >
                ゴミ箱
            </Button>
        </div>

        <!-- 公開前チェックの「見本ページの直し方を見る」が `#sample-pages` へ連れて来る -->
        <p
            v-if="sampleCount > 0"
            id="sample-pages"
            class="scroll-mt-20 text-sm text-muted-foreground"
            data-testid="sample-pages"
        >
            最初から入っている見本のページ（{{ sampleCount }}
            件）も、この一覧に「見本」の印を付けて並べています。見本は、同じ URL
            のページを作って差し替えるか、非公開にできます。公開前チェックもここを指します。
        </p>

        <div class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b text-left">
                        <th class="px-4 py-3 font-medium text-muted-foreground">
                            タイトル
                        </th>
                        <th class="px-4 py-3 font-medium text-muted-foreground">
                            URL
                        </th>
                        <th class="px-4 py-3 font-medium text-muted-foreground">
                            状態
                        </th>
                        <th class="px-4 py-3 font-medium text-muted-foreground">
                            管理
                        </th>
                        <th class="px-4 py-3 font-medium text-muted-foreground">
                            最終更新
                        </th>
                        <th class="w-28 px-4 py-3" />
                    </tr>
                </thead>
                <tbody>
                    <template v-for="row in rows" :key="row.key">
                        <tr
                            v-if="row.kind === 'page'"
                            class="border-b last:border-0 hover:bg-muted/50"
                            :data-testid="`page-row-${row.item.slug}`"
                        >
                            <td class="px-4 py-3">
                                <Link
                                    v-if="!trashed"
                                    :href="`/admin/pages/${row.item.id}/edit`"
                                    class="font-medium underline-offset-4 hover:underline"
                                    data-testid="page-title-link"
                                >
                                    {{ row.item.title }}
                                </Link>
                                <span v-else class="font-medium">{{
                                    row.item.title
                                }}</span>
                            </td>
                            <td
                                class="px-4 py-3 font-mono text-xs break-all text-muted-foreground"
                            >
                                /{{ row.item.slug }}
                            </td>
                            <td class="px-4 py-3">
                                <Badge
                                    :variant="
                                        statusVariant(row.item.publishState)
                                    "
                                >
                                    {{ row.item.statusLabel }}
                                </Badge>
                                <!-- 予約は日時が本体。バッジだけでは「いつ」が分からない -->
                                <span
                                    v-if="row.item.publishState === 'scheduled'"
                                    class="mt-1 block text-xs whitespace-nowrap text-muted-foreground"
                                    :data-testid="`page-scheduled-at-${row.item.slug}`"
                                >
                                    {{ row.item.publishedAtLocal }} に公開
                                </span>
                            </td>
                            <td class="px-4 py-3">
                                <span class="text-xs text-muted-foreground">
                                    {{
                                        row.item.managedBy === 'document'
                                            ? '本文はブロックで管理'
                                            : '本文はコードで管理'
                                    }}
                                </span>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                {{ formatDate(row.item.updatedAt) }}
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <Button
                                    v-if="trashed && canWrite"
                                    variant="ghost"
                                    size="sm"
                                    :data-testid="`page-restore-${row.item.slug}`"
                                    @click="restore(row.item)"
                                >
                                    復元する
                                </Button>
                                <Button
                                    v-else
                                    variant="ghost"
                                    size="sm"
                                    as-child
                                >
                                    <Link
                                        :href="`/admin/pages/${row.item.id}/edit`"
                                        >編集</Link
                                    >
                                </Button>
                            </td>
                        </tr>
                        <!--
                            見本の行。公開前チェックが `#sample-<key>` へ連れて来るので id を持つ。
                            直し方のボタンは、表の幅いっぱいに行の中へ並べる。
                        -->
                        <tr
                            v-else
                            :id="`sample-${row.sample.key}`"
                            class="scroll-mt-20 border-b bg-amber-500/5 last:border-0"
                            :data-testid="`sample-page-${row.sample.key}`"
                        >
                            <td colspan="6" class="px-4 py-3">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium">{{
                                        row.sample.title
                                    }}</span>
                                    <Badge
                                        variant="outline"
                                        class="border-amber-600/50 text-amber-800 dark:text-amber-300"
                                        >見本</Badge
                                    >
                                    <span
                                        class="font-mono text-xs text-muted-foreground"
                                        >{{ row.sample.path }}</span
                                    >
                                    <Badge
                                        :variant="
                                            row.sample.state === 'hidden'
                                                ? 'outline'
                                                : 'secondary'
                                        "
                                    >
                                        {{ row.sample.stateLabel }}
                                    </Badge>
                                </div>
                                <p class="mt-1 text-sm text-muted-foreground">
                                    {{ row.sample.note }}
                                </p>
                                <div class="mt-2 flex flex-wrap gap-2">
                                    <template
                                        v-for="action in row.sample.actions"
                                        :key="action.label"
                                    >
                                        <Button
                                            v-if="
                                                isToggle(action) &&
                                                canManageSamples
                                            "
                                            size="sm"
                                            :variant="
                                                action.kind === 'hide'
                                                    ? 'destructive'
                                                    : 'default'
                                            "
                                            :disabled="sendingSample"
                                            :data-testid="`sample-${action.kind}-${row.sample.key}`"
                                            @click="toggleSample(action)"
                                        >
                                            {{ action.label }}
                                        </Button>
                                        <Button
                                            v-else-if="action.kind === 'link'"
                                            size="sm"
                                            variant="outline"
                                            as-child
                                        >
                                            <Link :href="action.href ?? '#'">{{
                                                action.label
                                            }}</Link>
                                        </Button>
                                        <Button
                                            v-else-if="action.kind === 'view'"
                                            size="sm"
                                            variant="ghost"
                                            as-child
                                        >
                                            <a
                                                :href="action.href"
                                                target="_blank"
                                                rel="noopener"
                                                >{{ action.label }}</a
                                            >
                                        </Button>
                                    </template>
                                </div>
                                <p
                                    v-if="needsManager(row.sample)"
                                    class="mt-1 text-xs text-muted-foreground"
                                >
                                    非公開にする操作は、サイト設定を変更できる人だけが行えます。
                                </p>
                            </td>
                        </tr>
                    </template>
                    <tr v-if="emptyMessage !== null">
                        <td
                            colspan="6"
                            class="px-4 py-8 text-center text-muted-foreground"
                        >
                            {{ emptyMessage }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
