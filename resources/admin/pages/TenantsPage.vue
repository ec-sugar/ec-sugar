<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api, ApiError } from '../api.js';
import { titleOf } from '../navigation.js';
import { helpLink } from '../help/index.js';
import { firstError, formatDate } from '../format.js';
import { useOperation } from '../operation.js';
import { reloadTenants, rememberTenant } from '../tenants.js';
import { session } from '../session.js';
import { isOperatorOwner } from '../access.js';
import RecoveryPendingNotice from '../components/RecoveryPendingNotice.vue';
import UnusualSessionNotice from '../components/UnusualSessionNotice.vue';
import SinglePasskeyNotice from '../components/SinglePasskeyNotice.vue';
import AppButton from '../components/ui/AppButton.vue';
import AppField from '../components/ui/AppField.vue';
import AppInput from '../components/ui/AppInput.vue';
import AppNotice from '../components/ui/AppNotice.vue';
import AppPager from '../components/ui/AppPager.vue';
import AppPanel from '../components/ui/AppPanel.vue';
import AppReveal from '../components/ui/AppReveal.vue';
import AppTable from '../components/ui/AppTable.vue';
import AppText from '../components/ui/AppText.vue';
import CellTitle from '../components/ui/CellTitle.vue';
import EmptyState from '../components/ui/EmptyState.vue';
import ErrorState from '../components/ui/ErrorState.vue';
import FormActions from '../components/ui/FormActions.vue';
import LoadingText from '../components/ui/LoadingText.vue';
import PageHeader from '../components/ui/PageHeader.vue';
import StatusBadge from '../components/ui/StatusBadge.vue';

const PER_PAGE = 50;
const route = useRoute();
const router = useRouter();
const tenants = ref(null);
const meta = ref(null);
const error = ref(null);

const page = computed(() => {
    const n = Number.parseInt(String(route.query.page ?? '1'), 10);

    return Number.isSafeInteger(n) && n >= 1 ? n : 1;
});
const lastPage = computed(() => (meta.value ? Math.max(1, Math.ceil(meta.value.total / meta.value.per_page)) : 1));

async function loadTenants(n) {
    error.value = null;

    try {
        const result = await api('GET', `/api/tenants?page=${n}&per_page=${PER_PAGE}`);
        tenants.value = result.tenants;
        meta.value = result.meta;
        result.tenants.forEach((tenant) => rememberTenant(tenant.id, tenant.name));
    } catch (e) {
        error.value = e;
    }
}

watch(page, loadTenants, { immediate: true });

function go(n) {
    router.push({ query: n === 1 ? {} : { page: String(n) } });
}

// --- 店を作る（ADR 0117）---
// 運営のオーナーだけ（API が RequireOwner で断る。出し分けは見た目のためだけ）。作れるのは複数の店の形（shop_domain がある）のときだけで、
// 1 店舗の形ではボタンを出さない（サーバーも 409 で断る）。Web は依頼を置くだけで、店とその DB は queue の仕事が作る。
// 依頼が「待っている」「作っている」の間は数秒ごとに読み直し、できたら店の一覧も読み直す。画面を離れたら読み直しを止める
const STATUS = {
    queued: { label: '待っている', tone: 'neutral' },
    creating: { label: '作っている', tone: 'accent' },
    created: { label: 'できた', tone: 'ok' },
    failed: { label: '作れなかった', tone: 'danger' },
};
const POLL_MS = 3000;
const ACTIVE = new Set(['queued', 'creating']);

const owner = isOperatorOwner();
const requests = ref(null);
const shopDomain = ref(null);
const requestsError = ref(null);
const formOpen = ref(false);
const form = reactive({ id: '', label: '', name: '', owner_email: '' });
// アドレスの 1 段目を自分で変えるまでは、店の ID と同じにしておく（多くの店は同じ名前で足りる）
const labelEdited = ref(false);
const { pending: busy, errors: formErrors, error: formError, message, run } = useOperation();
let timer = null;
let leaving = false;

const canCreate = computed(() => owner && typeof shopDomain.value === 'string' && shopDomain.value !== '');
const hasActive = computed(() => (requests.value ?? []).some((r) => ACTIVE.has(r.status)));
const filled = computed(() => [form.id, form.label, form.name, form.owner_email].every((v) => v.trim() !== ''));

watch(() => form.id, (id) => {
    if (!labelEdited.value) {
        form.label = id;
    }
});

function editLabel(value) {
    labelEdited.value = true;
    form.label = value;
}

// 受け取った依頼の一覧を置く。待っている・作っている依頼が「できた」に変わったら、店の一覧の表と店の切り替えを読み直す。
// 待っている・作っている依頼が残っていれば、次の読み直しを予約する（応答が来てから予約するので重ならない）
async function applyRequests(result) {
    const known = requests.value !== null;
    const before = new Map((requests.value ?? []).map((r) => [r.id, r.status]));
    shopDomain.value = result?.shop_domain ?? null;
    requests.value = Array.isArray(result?.requests) ? result.requests : [];

    // 前に見た時に待っていた依頼か、前に見た後に置いてもうできていた依頼（queue がすぐ動いた時）。最初に開いた時は読み直さない
    const finished = known && requests.value.some((r) => r.status === 'created' && (ACTIVE.has(before.get(r.id)) || !before.has(r.id)));

    if (finished && !leaving) {
        await Promise.all([loadTenants(page.value), reloadTenants()]);
    }

    schedule();
}

async function loadRequests() {
    requestsError.value = null;

    try {
        await applyRequests(await api('GET', '/api/shop-requests'));
    } catch (e) {
        requestsError.value = e;
    }
}

function schedule() {
    clearTimeout(timer);
    timer = null;

    if (!leaving && hasActive.value) {
        timer = setTimeout(loadRequests, POLL_MS);
    }
}

if (owner) {
    loadRequests();
}

onBeforeUnmount(() => {
    leaving = true;
    clearTimeout(timer);
});

// 1 店舗の形の 409（Laravel の abort）には「見せてよい文」の印が無い。断った理由はサーバーが決めた文なので、文字としてそのまま出す
function withServerMessage(action) {
    return action().catch((e) => {
        if (e instanceof ApiError && e.status === 409 && typeof e.body?.message === 'string' && !e.body?.user_message) {
            e.body.user_message = e.body.message;
        }

        throw e;
    });
}

async function create() {
    const body = { id: form.id.trim(), label: form.label.trim(), name: form.name.trim(), owner_email: form.owner_email.trim() };
    const sent = await run('create', () => withServerMessage(() => api('POST', '/api/shop-requests', body)), {
        done: '店を作り始めました。できたら店のオーナーに招待のメールが届きます。',
        then: applyRequests,
    });

    if (sent) {
        Object.assign(form, { id: '', label: '', name: '', owner_email: '' });
        labelEdited.value = false;
        formOpen.value = false;
    }
}
</script>

<template>
    <PageHeader :title="titleOf('tenants')" :help="helpLink('tenants')">
        <template v-if="canCreate" #actions>
            <AppButton variant="primary" :disabled="formOpen" data-test="shop-create-open" @click="formOpen = true">店を作る</AppButton>
        </template>
    </PageHeader>
    <RecoveryPendingNotice />
    <UnusualSessionNotice />
    <SinglePasskeyNotice
        v-if="session.passkeys?.count === 1"
        :owner="isOperatorOwner()"
        :synced="session.passkeys.synced"
        link
        data-test="single-passkey"
    />
    <AppNotice v-if="message" tone="success" data-test="shop-create-message">{{ message }}</AppNotice>

    <AppReveal :show="canCreate && formOpen">
        <AppPanel
            as="form"
            title="店を作る"
            description="新しい店を作り、できたら最初の店のオーナーに招待のメールを送ります（数秒から数十秒かかります）。店の ID は後から変えられません。送るときは、パスキーでもう一度確認します。"
            novalidate
            data-test="shop-create-form"
            @submit.prevent="create"
        >
            <AppNotice v-if="formError" tone="error" data-test="shop-create-error">{{ formError }}</AppNotice>
            <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                <AppField label="店の ID" hint="英小文字・数字の 2〜32 文字（ハイフンは使えません）。管理画面の URL などに使い、後から変えられません" :error="firstError(formErrors, 'id')">
                    <AppInput v-model="form.id" maxlength="32" autocomplete="off" spellcheck="false" required data-test="shop-create-id" />
                </AppField>
                <AppField label="ショップのアドレス" hint="英小文字・数字・ハイフン。お客さんが開くアドレスになります" :error="firstError(formErrors, 'label')">
                    <div class="flex items-center gap-2">
                        <AppInput :model-value="form.label" class="min-w-0 flex-1" maxlength="63" autocomplete="off" spellcheck="false" required data-test="shop-create-label" @update:model-value="editLabel" />
                        <AppText as="span" tone="muted" mono nowrap data-test="shop-create-domain">.{{ shopDomain }}</AppText>
                    </div>
                </AppField>
                <AppField label="店の名前" hint="後から「設定」の「基本」で変えられます" :error="firstError(formErrors, 'name')">
                    <AppInput v-model="form.name" maxlength="100" autocomplete="off" required data-test="shop-create-name" />
                </AppField>
                <AppField label="店のオーナーのメールアドレス" hint="招待のメールが届きます" :error="firstError(formErrors, 'owner_email')">
                    <AppInput v-model="form.owner_email" type="email" maxlength="254" autocomplete="off" required data-test="shop-create-email" />
                </AppField>
            </div>
            <FormActions>
                <AppButton variant="ghost" :disabled="busy !== null" @click="formOpen = false">やめる</AppButton>
                <AppButton type="submit" variant="primary" :disabled="busy !== null || !filled" :loading="busy === 'create'" data-test="shop-create-send">店を作る</AppButton>
            </FormActions>
        </AppPanel>
    </AppReveal>

    <ErrorState v-if="error" :error="error" />
    <AppPanel v-else>
        <LoadingText v-if="tenants === null && !error" />
        <template v-else-if="tenants !== null">
            <EmptyState v-if="tenants.length === 0" icon="building" title="店はまだありません">
                {{ canCreate ? '右上の「店を作る」から作れます。' : '店はサーバーのコマンド（make tenant）で作ります。' }}
            </EmptyState>
            <AppTable v-else label="店の一覧" stack>
                <thead>
                    <tr><th>名前</th><th>ID</th><th>ドメイン</th></tr>
                </thead>
                <tbody>
                    <tr v-for="tenant in tenants" :key="tenant.id" data-test="tenant-row">
                        <td><CellTitle :label="tenant.name" :to="{ name: 'tenant', params: { tenant: tenant.id } }" /></td>
                        <td data-label="ID"><AppText as="span" tone="soft" size="xs" mono>{{ tenant.id }}</AppText></td>
                        <td data-label="ドメイン"><AppText as="span" tone="muted">{{ tenant.domains.join('、') }}</AppText></td>
                    </tr>
                </tbody>
            </AppTable>
            <AppPager :page="page" :last-page="lastPage" :total="meta.total" @go="go" />
        </template>
    </AppPanel>

    <!-- 作った店の依頼（運営のオーナーだけ）。1 店舗の形でも、前に置いた依頼があれば出す -->
    <AppPanel
        v-if="owner && (canCreate || requestsError || (requests ?? []).length > 0)"
        title="作った店の依頼"
        description="新しい順に 50 件まで。作れなかった依頼は、理由を確認して店の ID かアドレスを変えて作り直してください。"
        data-test="shop-requests"
    >
        <AppNotice v-if="requestsError" tone="error" :live="false">依頼の一覧を読み込めませんでした。画面を読み込み直してください。</AppNotice>
        <LoadingText v-else-if="requests === null" />
        <EmptyState v-else-if="requests.length === 0" title="まだ依頼はありません" data-test="shop-requests-empty" />
        <AppTable v-else label="作った店の依頼" stack>
            <thead>
                <tr><th>店</th><th>アドレス</th><th>店のオーナー</th><th>状態</th><th>依頼した日時</th></tr>
            </thead>
            <tbody>
                <tr v-for="request in requests" :key="request.id" :data-status="request.status" data-test="shop-request-row">
                    <td>
                        <CellTitle :label="request.name" :sub="request.tenant_id" :to="request.status === 'created' ? { name: 'tenant', params: { tenant: request.tenant_id } } : null" />
                    </td>
                    <td data-label="アドレス"><AppText as="span" tone="muted" mono break-all>{{ request.domain }}</AppText></td>
                    <td data-label="店のオーナー"><AppText as="span" tone="muted" break-all>{{ request.owner_email }}</AppText></td>
                    <td data-label="状態">
                        <div class="flex flex-col gap-1">
                            <StatusBadge :tone="STATUS[request.status]?.tone ?? 'neutral'" data-test="shop-request-status">{{ STATUS[request.status]?.label ?? request.status }}</StatusBadge>
                            <AppText v-if="request.status === 'failed' && request.failure" as="span" tone="danger" size="sm" data-test="shop-request-failure">{{ request.failure }}</AppText>
                        </div>
                    </td>
                    <td data-label="依頼した日時"><AppText as="span" tone="muted" nowrap>{{ formatDate(request.created_at) }}</AppText></td>
                </tr>
            </tbody>
        </AppTable>
    </AppPanel>
</template>
