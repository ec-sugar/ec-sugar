<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { api, ApiError, describe } from '../api.js';
import { errorsOf, firstError } from '../format.js';
import { mountTurnstile } from '../turnstile.js';
import AppButton from '../components/ui/AppButton.vue';
import AppCheckbox from '../components/ui/AppCheckbox.vue';
import AppField from '../components/ui/AppField.vue';
import AppInput from '../components/ui/AppInput.vue';
import AppNotice from '../components/ui/AppNotice.vue';
import AppText from '../components/ui/AppText.vue';
import AuthLayout from '../components/ui/AuthLayout.vue';
import DescriptionList from '../components/ui/DescriptionList.vue';
import LoadingText from '../components/ui/LoadingText.vue';
import TextLink from '../components/ui/TextLink.vue';

// ショップの申し込み（SaaS の区切り 4、ADR 0118）。誰でも開ける。受け付けているのは、設置した人が有効にしたサーバーだけ。
//   email   メールアドレスを入れる（鍵があればボットの確認）→ 確認コードがメールで届く
//   code    確認コードを入れる
//   shop    ショップの名前とアドレスを決める（規約を示しているサーバーでは同意）
//   waiting ショップを用意している（数秒ごとに様子を聞く）
//   created できた。管理画面への招待のメールが届いている（パスキーの登録はそのリンクから）
//   failed  用意できなかった（名前とアドレスを選び直せる）
// 申し込みの ID とブラウザの印は、この画面のメモリの中だけに持つ（URL・保存領域に置かない）。読み込み直すと最初から
const POLL_MS = 5000;
const state = ref('loading'); // loading | closed | email | code | shop | waiting | created | failed
const settings = ref(null);
const email = ref('');
const code = ref('');
const name = ref('');
const label = ref('');
const terms = ref(false);
const busy = ref(false);
const error = ref(null);
const errors = ref({});
const failure = ref(null);
const domain = ref(null);
const botToken = ref(null);
const botBox = ref(null);
const botFailed = ref(false);
let who = null;
let bot = null;
let timer = null;

const address = computed(() => `${label.value.trim().toLowerCase() || 'your-shop'}.${settings.value?.shop_domain ?? ''}`);
const steps = computed(() => ({ email: 1, code: 2, shop: 3, failed: 3 })[state.value] ?? null);
const canStart = computed(() => email.value.trim() !== '' && (!settings.value?.turnstile_site_key || botToken.value !== null));
const canAsk = computed(() => name.value.trim() !== '' && label.value.trim().length >= 3 && (!settings.value?.terms_url || terms.value));
const facts = computed(() => [
    { label: 'ショップのアドレス', value: domain.value ?? '' },
    { label: '招待のメールの宛先', value: email.value.trim() },
]);

onMounted(async () => {
    try {
        settings.value = await api('GET', '/auth/signup');
    } catch {
        settings.value = { enabled: false };
    }

    state.value = settings.value?.enabled === true ? 'email' : 'closed';
});

// ボットの確認の部品は、メールアドレスの段にいる間だけ出す（段を移る前に片付け、戻ったら出し直す）
watch(state, async (now, before) => {
    if (before === 'email') {
        bot?.remove();
        bot = null;
    }

    if (now !== 'email' || !settings.value?.turnstile_site_key) {
        return;
    }

    await nextTick();

    try {
        bot = await mountTurnstile(botBox.value, settings.value.turnstile_site_key, (token) => {
            botToken.value = token;
        });
    } catch {
        botFailed.value = true;
    }
});

onBeforeUnmount(() => {
    clearTimeout(timer);
    bot?.remove();
});

async function run(work) {
    busy.value = true;
    error.value = null;
    errors.value = {};

    try {
        await work();
    } catch (e) {
        errors.value = errorsOf(e);
        error.value = e instanceof ApiError && e.status === 429 ? '操作が続いたため、少し時間をおいてからお試しください。' : describe(e);
    } finally {
        busy.value = false;
    }
}

function start() {
    return run(async () => {
        try {
            who = await api('POST', '/auth/signup/start', { email: email.value.trim(), ...(botToken.value ? { turnstile: botToken.value } : {}) });
        } catch (e) {
            // 確認の印は 1 回しか使えないので、断られたらやり直す
            bot?.reset();

            throw e;
        }

        code.value = '';
        state.value = 'code';
    });
}

function verify() {
    return run(async () => {
        await api('POST', '/auth/signup/verify', { ...who, code: code.value.trim() });
        state.value = 'shop';
    });
}

function ask() {
    return run(async () => {
        const answer = await api('POST', '/auth/signup/shop', { ...who, name: name.value.trim(), label: label.value.trim().toLowerCase(), terms: terms.value });
        domain.value = typeof answer?.domain === 'string' ? answer.domain : null;
        failure.value = null;
        state.value = 'waiting';
        timer = setTimeout(poll, POLL_MS);
    });
}

async function poll() {
    try {
        const answer = await api('POST', '/auth/signup/status', who);

        if (answer?.step === 'created') {
            state.value = 'created';

            return;
        }

        if (answer?.step === 'failed') {
            failure.value = typeof answer.failure === 'string' ? answer.failure : null;
            state.value = 'failed';

            return;
        }
    } catch {
        // 通信の乱れや回数の枠は、次の回で聞き直す
    }

    timer = setTimeout(poll, POLL_MS);
}

function restart() {
    who = null;
    code.value = '';
    error.value = null;
    errors.value = {};
    state.value = 'email';
}
</script>

<template>
    <AuthLayout title="ショップを申し込む" heading="EC-SUGAR でショップをはじめる" lead="メールアドレスを確認して、ショップの名前とアドレスを決めるだけで、あなたのショップができます。">
        <LoadingText v-if="state === 'loading'">読み込んでいます…</LoadingText>

        <AppNotice v-else-if="state === 'closed'" tone="info">
            <span data-test="signup-closed">このサーバーでは、ショップの申し込みを受け付けていません。</span>
        </AppNotice>

        <template v-else>
            <AppText v-if="steps" tone="muted" data-test="signup-step">ステップ {{ steps }} / 3</AppText>

            <form v-if="state === 'email'" class="flex flex-col gap-5" novalidate data-test="signup-email-form" @submit.prevent="start">
                <AppField label="メールアドレス" hint="確認コードをお送りします。ショップの管理画面のログインにも使うアドレスです" :error="firstError(errors, 'email')">
                    <AppInput v-model="email" type="email" maxlength="254" autocomplete="email" required data-test="signup-email" />
                </AppField>
                <div v-if="settings.turnstile_site_key" ref="botBox" data-test="signup-bot" />
                <AppNotice v-if="botFailed" tone="error">確認の部品を読み込めませんでした。ページを読み込み直してください。</AppNotice>
                <AppNotice v-if="error" tone="error" data-test="signup-error">{{ error }}</AppNotice>
                <AppButton type="submit" variant="primary" size="lg" :disabled="busy || !canStart" :loading="busy" data-test="signup-start">確認コードを送る</AppButton>
            </form>

            <form v-else-if="state === 'code'" class="flex flex-col gap-5" novalidate data-test="signup-code-form" @submit.prevent="verify">
                <AppText tone="muted">{{ email.trim() }} に、6 桁の確認コードを送りました（15 分間有効です）。届かないときは、迷惑メールのフォルダもご確認ください。</AppText>
                <AppField label="確認コード" :error="firstError(errors, 'code')">
                    <AppInput v-model="code" inputmode="numeric" maxlength="16" autocomplete="one-time-code" required data-test="signup-code" />
                </AppField>
                <AppNotice v-if="error" tone="error" data-test="signup-error">{{ error }}</AppNotice>
                <AppButton type="submit" variant="primary" size="lg" :disabled="busy || code.trim() === ''" :loading="busy" data-test="signup-verify">確認する</AppButton>
                <AppButton type="button" variant="ghost" :disabled="busy" data-test="signup-restart" @click="restart">メールアドレスを入れ直す</AppButton>
            </form>

            <form v-else-if="state === 'shop' || state === 'failed'" class="flex flex-col gap-5" novalidate data-test="signup-shop-form" @submit.prevent="ask">
                <AppNotice v-if="state === 'failed'" tone="error">
                    <span data-test="signup-failed">{{ failure ?? 'ショップを用意できませんでした。' }} お手数ですが、もう一度お試しください。</span>
                </AppNotice>
                <AppField label="ショップの名前" hint="お客さんに見える名前です。後から管理画面で変えられます（1〜100 文字）" :error="firstError(errors, 'name')">
                    <AppInput v-model="name" maxlength="100" required data-test="signup-name" />
                </AppField>
                <AppField label="ショップのアドレス" :hint="`英小文字・数字・ハイフンの 3〜32 文字。あなたのショップのアドレスは ${address} になります`" :error="firstError(errors, 'label')">
                    <AppInput v-model="label" maxlength="32" autocapitalize="none" autocomplete="off" spellcheck="false" required data-test="signup-label" />
                </AppField>
                <div v-if="settings.terms_url" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                    <AppCheckbox v-model="terms" label="利用規約に同意します" test="signup-terms" />
                    <AppButton variant="ghost" size="sm" :href="settings.terms_url" data-test="signup-terms-link">利用規約を読む</AppButton>
                </div>
                <AppNotice v-if="error" tone="error" data-test="signup-error">{{ error }}</AppNotice>
                <AppButton type="submit" variant="primary" size="lg" :disabled="busy || !canAsk" :loading="busy" data-test="signup-ask">ショップを作る</AppButton>
            </form>

            <div v-else-if="state === 'waiting'" class="flex flex-col gap-5" data-test="signup-waiting">
                <LoadingText>ショップを用意しています。1 分ほどかかることがあります。このままお待ちください…</LoadingText>
            </div>

            <div v-else-if="state === 'created'" class="flex flex-col gap-5" data-test="signup-created">
                <AppNotice tone="success">ショップができました。</AppNotice>
                <DescriptionList :items="facts" />
                <AppText>管理画面への招待のメールをお送りしました。メールのリンクを開いて、この端末にパスキー（指紋や顔、画面のロックでのログイン）を登録すると、ショップの準備をはじめられます。</AppText>
                <AppText tone="muted">ショップは準備中の状態ではじまります。商品を登録して、公開の準備ができたら管理画面から公開します。</AppText>
            </div>
        </template>

        <template #footer>すでにショップをお持ちの方は、<TextLink :to="{ name: 'login' }">ログイン</TextLink>へ。</template>
    </AuthLayout>
</template>
