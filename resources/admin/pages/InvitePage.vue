<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api, ApiError, describe } from '../api.js';
import { handEnrollmentToken } from '../enrollment.js';
import { errorsOf, firstError, formatDate } from '../format.js';
import { session } from '../session.js';
import { reloadTenants } from '../tenants.js';
import AppButton from '../components/ui/AppButton.vue';
import AppField from '../components/ui/AppField.vue';
import AppInput from '../components/ui/AppInput.vue';
import AppNotice from '../components/ui/AppNotice.vue';
import AppText from '../components/ui/AppText.vue';
import AuthLayout from '../components/ui/AuthLayout.vue';
import DescriptionList from '../components/ui/DescriptionList.vue';
import LoadingText from '../components/ui/LoadingText.vue';

// 店の人の招待を受ける（ADR 0116）。メールのリンク（/invite#トークン）から開く。ログインしていなくても開ける。
// トークンは URL の断片（#。サーバーのログにも Referer にも出ない）で届き、読んだらすぐ URL と履歴から消す（/enroll と同じ）。
// 受けた後の行き先はサーバーが決める（next）:
//   enroll  アカウントが無かった → パスキーの登録の画面へ（登録トークンは URL に載せず、メモリの中で渡す。enrollment.js）
//   login   アカウントがある・ログインしていない → ログインの画面へ（ログインしたらその店へ）
//   done    ログイン中のアカウントで受けた → その店へ
// 使えない招待（期限切れ・取り消し・使用済み）・別のアカウントでログイン中は、サーバーの文をそのまま文字として出す
const route = useRoute();
const router = useRouter();
const state = ref('checking'); // checking | invalid | ready
const invitation = ref(null);
const name = ref('');
const busy = ref(false);
const error = ref(null);
const errors = ref({});
// 受けるときに送るトークン（画面の中だけに持つ。URL・保存領域・ログに出さない）
let token = null;
let started = false;

const facts = computed(() => (invitation.value === null ? [] : [
    { label: 'ショップ', value: invitation.value.shop },
    { label: '権限', value: invitation.value.level_label },
    { label: '招待の期限', value: formatDate(invitation.value.expires_at) },
]));
const heading = computed(() => (invitation.value ? `「${invitation.value.shop}」への招待` : 'EC-SUGAR 管理画面への招待'));

watch(() => route.hash, (hash) => {
    if (hash.length > 1 || !started) {
        started = true;
        begin(hash.slice(1));
    }
}, { immediate: true });

async function begin(value) {
    state.value = 'checking';
    invitation.value = null;
    error.value = null;
    errors.value = {};
    token = null;
    await router.replace({ path: '/invite', hash: '' });

    if (!/^[0-9a-f]{64}$/.test(value)) {
        state.value = 'invalid';

        return;
    }

    try {
        invitation.value = await api('POST', '/auth/invitation', { token: value });
        token = value;
        state.value = 'ready';
    } catch (e) {
        state.value = 'invalid';
        error.value = describe(e);
    }
}

async function accept() {
    busy.value = true;
    error.value = null;
    errors.value = {};

    try {
        const result = await api('POST', '/auth/invitation/accept', {
            token,
            ...(invitation.value.needs_name ? { name: name.value.trim() } : {}),
        });
        const shop = invitation.value.shop;
        const tenant = typeof result?.tenant === 'string' && /^[a-z0-9][a-z0-9_-]{0,62}$/.test(result.tenant) ? result.tenant : null;
        token = null;

        if (result?.next === 'enroll') {
            handEnrollmentToken(result.enrollment_token);
            await router.replace({ name: 'enroll' });
        } else if (result?.next === 'login') {
            session.notice = `「${shop}」が追加されました。パスキーでログインしてください。`;
            session.returnTo = tenant ? `/tenants/${tenant}` : null;
            await router.replace({ name: 'login' });
        } else {
            // ログイン中のアカウントに店が増えたので、店の一覧と段階を読み直してからその店へ
            await reloadTenants();
            await router.replace(tenant ? { name: 'tenant', params: { tenant } } : { name: 'home' });
        }
    } catch (e) {
        if (e instanceof ApiError && e.status === 404) {
            state.value = 'invalid';
            token = null;
        }

        errors.value = errorsOf(e);
        error.value = describe(e);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AuthLayout title="招待を受ける" :heading="heading" lead="ショップの管理画面に、メンバーとして参加します。">
        <LoadingText v-if="state === 'checking'">招待のリンクを確認しています…</LoadingText>
        <AppNotice v-else-if="state === 'invalid'" tone="error">
            <span data-test="invite-invalid">{{ error ?? 'この招待のリンクは使えません。届いたメールのリンクを、もう一度開き直してください。' }}</span>
        </AppNotice>
        <form v-else class="flex flex-col gap-5" novalidate data-test="invite-form" @submit.prevent="accept">
            <DescriptionList :items="facts" data-test="invite-facts" />
            <AppText v-if="session.operator" tone="muted" data-test="invite-signed-in">ログイン中のアカウント（{{ session.operator.email }}）で受けます。</AppText>
            <template v-else-if="invitation.needs_name">
                <AppText tone="muted">はじめての方は、お名前を入れてから受けます。次の画面で、この端末にパスキーを登録します。</AppText>
                <AppField label="お名前" hint="管理画面のメンバーの一覧に表示されます（1〜100 文字）" :error="firstError(errors, 'name')">
                    <AppInput v-model="name" maxlength="100" autocomplete="name" required data-test="invite-name" />
                </AppField>
            </template>
            <AppText v-else tone="muted">受けた後、いつものパスキーでログインします。</AppText>
            <AppNotice v-if="error" tone="error" data-test="invite-error">{{ error }}</AppNotice>
            <AppButton type="submit" variant="primary" size="lg" :disabled="busy || (invitation.needs_name && !session.operator && name.trim() === '')" :loading="busy" data-test="invite-accept">招待を受ける</AppButton>
        </form>
    </AuthLayout>
</template>
