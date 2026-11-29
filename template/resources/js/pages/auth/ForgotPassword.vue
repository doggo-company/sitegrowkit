<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import { email } from '@/routes/password';

defineOptions({
    layout: {
        title: 'パスワードの再設定',
        description: '新しいパスワードを決め直します',
    },
});

defineProps<{
    status?: string;
    desktopNative?: boolean;
}>();
</script>

<template>
    <Head title="パスワードの再設定" />

    <div
        v-if="status"
        class="mb-4 text-center text-sm font-medium text-green-600"
    >
        {{ status }}
    </div>

    <div class="space-y-6">
        <div
            v-if="desktopNative"
            class="space-y-3 rounded-md border p-4 text-sm"
            data-test="desktop-native-reset-guide"
        >
            <p class="font-medium">このサイトからはメールを送りません</p>
            <p>
                このパソコンの SiteGrowKit
                アプリで作ったサイトです。アプリのサイト一覧で「ログイン情報・再設定」を押し、「再設定画面を開く」から新しいパスワードを決めてください。
            </p>
            <p class="text-muted-foreground">記事や画像はそのまま残ります。</p>
        </div>

        <Form v-else v-bind="email.form()" v-slot="{ errors, processing }">
            <div class="grid gap-2">
                <Label for="email">メールアドレス</Label>
                <Input
                    id="email"
                    type="email"
                    name="email"
                    autocomplete="off"
                    autofocus
                    placeholder="email@example.com"
                />
                <InputError :message="errors.email" />
            </div>

            <div class="my-6 flex items-center justify-start">
                <Button
                    class="w-full"
                    :disabled="processing"
                    data-test="email-password-reset-link-button"
                >
                    <Spinner v-if="processing" />
                    再設定リンクを送信
                </Button>
            </div>
        </Form>

        <div class="space-x-1 text-center text-sm text-muted-foreground">
            <span>または</span>
            <TextLink :href="login()">ログイン画面へ戻る</TextLink>
        </div>
    </div>
</template>
