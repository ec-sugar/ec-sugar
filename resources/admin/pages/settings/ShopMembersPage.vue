<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { LEVEL_LABELS } from '../../access.js';
import { api } from '../../api.js';
import { firstError, formatDate } from '../../format.js';
import { crumbsFor, titleOf } from '../../navigation.js';
import { helpLink } from '../../help/index.js';
import { useOperation } from '../../operation.js';
import { reloadTenants, tenantName } from '../../tenants.js';
import AppButton from '../../components/ui/AppButton.vue';
import AppField from '../../components/ui/AppField.vue';
import AppInput from '../../components/ui/AppInput.vue';
import AppNotice from '../../components/ui/AppNotice.vue';
import AppPanel from '../../components/ui/AppPanel.vue';
import AppSelect from '../../components/ui/AppSelect.vue';
import AppTable from '../../components/ui/AppTable.vue';
import AppText from '../../components/ui/AppText.vue';
import CellTitle from '../../components/ui/CellTitle.vue';
import ConfirmButton from '../../components/ui/ConfirmButton.vue';
import EmptyState from '../../components/ui/EmptyState.vue';
import ErrorState from '../../components/ui/ErrorState.vue';
import FormActions from '../../components/ui/FormActions.vue';
import LoadingText from '../../components/ui/LoadingText.vue';
import PageHeader from '../../components/ui/PageHeader.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import SettingsLayout from '../../components/SettingsLayout.vue';

// 店のメンバー（ADR 0116）。この店の店のオーナーだけ（API が RequireShopOwner で断る。出し分けは見た目のためだけ）。
// 見えるのはこの店の権限のある人と、この店の受け付け中の招待だけ。招待・権限の変更・解除・招待の取り消しは、
// パスキーでもう一度確認してから（サーバーの再確認。useOperation が 423 を受けて確認の窓を出す）。
// 招待を送ったら「送りました」とだけ出す（そのアドレスのアカウントがあるかは、サーバーも答えない）
const props = defineProps({ tenant: { type: String, required: true } });

const data = ref(null);
const loadError = ref(null);
const { pending: busy, errors: formErrors, error, message, run: send } = useOperation();
const form = reactive({ email: '', level: 'read' });
// 権限の選択の欄を作り直す印（変更を断られた時に、欄を今の権限へ戻す）
const selects = ref(0);

const members = computed(() => data.value?.members ?? []);
const invitations = computed(() => data.value?.invitations ?? []);
const crumbs = computed(() => crumbsFor('settings-members', props.tenant, tenantName(props.tenant)));

function path(suffix = '') {
    return `/api/tenants/${encodeURIComponent(props.tenant)}/members${suffix}`;
}

async function load() {
    data.value = null;
    loadError.value = null;

    try {
        data.value = await api('GET', path());
    } catch (e) {
        loadError.value = e;
    }
}

watch(() => props.tenant, load, { immediate: true });

// 変えた後の一覧（応答はどれも同じ形）を受け取る。できたら true
function run(name, action, done) {
    return send(name, action, {
        done,
        then: (result) => {
            data.value = { members: result?.members ?? [], invitations: result?.invitations ?? [] };
        },
    });
}

async function invite() {
    const sent = await run('invite', () => api('POST', path('/invitations'), { email: form.email, level: form.level }), '招待のメールを送りました。');

    if (sent) {
        form.email = '';
    }
}

function revoke(invitation) {
    return run(`revoke-${invitation.id}`, () => api('DELETE', path(`/invitations/${encodeURIComponent(invitation.id)}`)), `${invitation.email} への招待を取り消しました。`);
}

async function setLevel(member, level) {
    const changed = await run(`level-${member.id}`, () => api('PUT', path(`/${encodeURIComponent(member.id)}`), { level }), `${member.name} の権限を「${LEVEL_LABELS[level] ?? level}」にしました。`);

    // 断られた（最後の店のオーナーを下げるなど）ら、選択の欄を作り直して元の権限に戻す（欄は選んだ値のまま残るため）
    if (!changed) {
        selects.value += 1;
    }

    // 自分の段階を変えたら、メニューとボタンの出し分け（店の一覧の段階と店のオーナーの印）を読み直す
    if (changed && member.me) {
        await reloadTenants();
    }
}

function remove(member) {
    return run(`remove-${member.id}`, () => api('DELETE', path(`/${encodeURIComponent(member.id)}`)), `${member.name} をこの店のメンバーから解除しました。`);
}
</script>

<template>
    <SettingsLayout :tenant="tenant">
        <PageHeader :help="helpLink('settings-members', tenant)" :title="titleOf('settings-members')" :crumbs="crumbs" />
        <AppNotice v-if="message" tone="success" data-test="shop-members-message">{{ message }}</AppNotice>
        <AppNotice v-if="error" tone="error" data-test="shop-members-error">{{ error }}</AppNotice>

        <ErrorState v-if="loadError" :error="loadError" />
        <LoadingText v-else-if="data === null" />
        <template v-else>
            <AppPanel
                as="form"
                title="メンバーを招待"
                description="招待のメールが届き、受けた人はリンクからこの店の管理画面に入れるようになります（アカウントが無い人は、名前とパスキーを登録します）。リンクは 1 回だけ・期限つきで使えます。送るときは、パスキーでもう一度確認します。"
                novalidate
                data-test="shop-invite-form"
                @submit.prevent="invite"
            >
                <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                    <AppField label="メールアドレス" :error="firstError(formErrors, 'email')">
                        <AppInput v-model="form.email" type="email" maxlength="254" autocomplete="off" required data-test="shop-invite-email" />
                    </AppField>
                    <AppField label="権限" :error="firstError(formErrors, 'level')">
                        <AppSelect v-model="form.level" data-test="shop-invite-level">
                            <option v-for="(label, level) in LEVEL_LABELS" :key="level" :value="level">{{ label }}</option>
                        </AppSelect>
                    </AppField>
                </div>
                <FormActions>
                    <AppButton type="submit" variant="primary" :disabled="busy !== null || form.email.trim() === ''" :loading="busy === 'invite'" data-test="shop-invite-send">招待を送る</AppButton>
                </FormActions>
            </AppPanel>

            <AppPanel title="受け付け中の招待" description="まだ受けられていない招待です。期限が過ぎた招待と、受けられた招待はここから消えます。同じアドレスにもう一度送ると、前のリンクは使えなくなります。" data-test="shop-invitations">
                <EmptyState v-if="invitations.length === 0" title="受け付け中の招待はありません" data-test="shop-invitations-empty" />
                <AppTable v-else label="受け付け中の招待" stack>
                    <thead>
                        <tr><th>メールアドレス</th><th>権限</th><th>期限</th><th><span class="sr-only">操作</span></th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="invitation in invitations" :key="invitation.id" data-test="shop-invitation-row">
                            <td>{{ invitation.email }}</td>
                            <td data-label="権限">{{ LEVEL_LABELS[invitation.level] ?? invitation.level }}</td>
                            <td data-label="期限"><AppText as="span" tone="muted" nowrap>{{ formatDate(invitation.expires_at) }}</AppText></td>
                            <td>
                                <div class="flex flex-wrap justify-end gap-2">
                                    <ConfirmButton
                                        label="取り消す"
                                        confirm-label="招待を取り消す"
                                        :disabled="busy !== null"
                                        :loading="busy === `revoke-${invitation.id}`"
                                        test="shop-invitation-revoke"
                                        @confirm="revoke(invitation)"
                                    >
                                        このリンクは使えなくなります。
                                    </ConfirmButton>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </AppTable>
            </AppPanel>

            <AppPanel
                title="メンバー"
                description="この店の管理画面を使える人です。閲覧は見るだけ、運用は商品・設定・発送・個人情報の表示、会計は運用に加えて取消と返金・お支払いの設定、店のオーナーは会計に加えて店の名前・サンプルの削除・App のデータの削除・このメンバーの画面を使えます。権限を変える・解除するときは、パスキーでもう一度確認します。店のオーナーは最低 1 人必要です。"
                data-test="shop-members"
            >
                <AppTable label="メンバー" stack>
                    <thead>
                        <tr><th>メンバー</th><th>権限</th><th>最後のログイン</th><th><span class="sr-only">操作</span></th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="member in members" :key="member.id" data-test="shop-member-row">
                            <td>
                                <div class="flex flex-wrap items-center gap-2">
                                    <CellTitle :label="member.name" :sub="member.email" />
                                    <StatusBadge v-if="member.me" tone="accent" data-test="shop-member-me">あなた</StatusBadge>
                                    <StatusBadge v-if="member.kind === 'operator'" tone="neutral" data-test="shop-member-operator">運営のメンバー</StatusBadge>
                                    <StatusBadge v-if="!member.active" tone="neutral">停止中</StatusBadge>
                                </div>
                            </td>
                            <td data-label="権限">
                                <AppSelect :key="`${member.id}-${selects}`" :model-value="member.level" :disabled="busy !== null" :aria-label="`${member.name} の権限`" data-test="shop-member-level" @update:model-value="(level) => setLevel(member, level)">
                                    <option v-for="(label, level) in LEVEL_LABELS" :key="level" :value="level">{{ label }}</option>
                                </AppSelect>
                            </td>
                            <td data-label="最後のログイン"><AppText as="span" tone="muted" nowrap>{{ formatDate(member.last_login_at) }}</AppText></td>
                            <td>
                                <!-- 自分は解除しない（この画面に戻れなくなる。ほかの店のオーナーに頼む） -->
                                <div v-if="!member.me" class="flex flex-wrap justify-end gap-2">
                                    <ConfirmButton
                                        label="解除"
                                        :confirm-label="`${member.name} を解除する`"
                                        :disabled="busy !== null"
                                        :loading="busy === `remove-${member.id}`"
                                        test="shop-member-remove"
                                        @confirm="remove(member)"
                                    >
                                        この店の管理画面に入れなくなります。
                                    </ConfirmButton>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </AppTable>
            </AppPanel>
        </template>
    </SettingsLayout>
</template>
