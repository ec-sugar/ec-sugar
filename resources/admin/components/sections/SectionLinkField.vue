<script setup>
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { useRoute } from 'vue-router';
import { findProducts, findTarget, GROUP_LABELS, isLinkLike, isProductPath, LINK_MAX, linkProblem, loadLinkTargets, normalize, optionOf } from '../../linkTargets.js';
import AppField from '../ui/AppField.vue';
import AppText from '../ui/AppText.vue';
import LinkCombobox from '../ui/LinkCombobox.vue';

// セクションのリンクの欄（欄の種類 link）: 行き先を一覧から選ぶか、パス・URL をそのまま打つ。
// - 一覧はサーバーの候補（GET …/link-targets）: ショップのページ・カテゴリ・自由なページ（下書きの印）・使っている App の入口。
//   商品は数が多いので、言葉を打ったときだけ名前で探す（0.25 秒待ってから）
// - 保存する値は今までどおりのパスか https の URL（確認はサーバー）。形の誤り（http・javascript: など）は保存の前に欄の下で知らせる
// - 選んだ・打った値が一覧に当たれば、その名前を欄の下に出す（商品のパスはサーバーに名前を聞く）
// 店はページの編集の画面の経路（/tenants/:tenant/…）から取る
const model = defineModel({ type: [String, null], default: null });
const props = defineProps({
    spec: { type: Object, required: true },
    error: { type: String, default: null },
    disabled: { type: Boolean, default: false },
    test: { type: String, default: null },
});

const SEARCH_AFTER_MS = 250;
const route = useRoute();
const tenant = computed(() => String(route.params.tenant ?? ''));
const describedId = useId();

const targets = ref(null);
const loadFailed = ref(false);
const query = ref('');
const found = ref([]);
const foundMore = ref(false);
const searching = ref(false);
// 名前を引いた商品（パス → 候補）。一覧の検索の結果からも足す
const known = ref(new Map());
let timer = null;
let serial = 0;

const problem = computed(() => linkProblem(model.value));
// 打っている値の誤りを先に（前の保存で断られた文が残っていても、今の値の誤りを出す）
const shownError = computed(() => problem.value ?? props.error);

async function ensureTargets() {
    if (targets.value !== null || tenant.value === '') {
        return;
    }

    try {
        const data = await loadLinkTargets(tenant.value);
        targets.value = data.targets;
        loadFailed.value = false;
    } catch {
        loadFailed.value = true;
    }
}

function remember(products) {
    const next = new Map(known.value);
    products.forEach((p) => next.set(p.path, p));
    known.value = next;
}

// 商品のパスの名前を引く（一覧に無ければ）
async function resolveProduct(value) {
    if (!isProductPath(value) || known.value.has(value.toLowerCase()) || tenant.value === '') {
        return;
    }

    try {
        remember((await findProducts(tenant.value, { path: value })).products);
    } catch {
        // 名前が出ないだけ（欄はそのまま使える）
    }
}

function search(text) {
    clearTimeout(timer);
    query.value = text;
    const words = text.trim();

    if (words === '' || isLinkLike(words)) {
        found.value = [];
        foundMore.value = false;
        searching.value = false;

        return;
    }

    searching.value = true;
    const mine = ++serial;
    timer = setTimeout(async () => {
        try {
            const data = await findProducts(tenant.value, { q: words.slice(0, 100) });

            if (mine === serial) {
                found.value = data.products;
                foundMore.value = data.more.products;
                remember(data.products);
            }
        } catch {
            if (mine === serial) {
                found.value = [];
            }
        } finally {
            if (mine === serial) {
                searching.value = false;
            }
        }
    }, SEARCH_AFTER_MS);
}

// 候補の絞り込み: 言葉なら名前（とパス）に含むもの、パスならその頭から始まるもの、空なら全部
const groups = computed(() => {
    if (targets.value === null) {
        return [];
    }

    const text = query.value.trim();
    const link = text !== '' && isLinkLike(text);

    if (link && !text.startsWith('/')) {
        return [];
    }

    const word = normalize(text);
    const match = (t) => text === '' || (link ? t.path.toLowerCase().startsWith(text.toLowerCase()) : normalize(t.label).includes(word) || t.path.includes(word));
    const byKind = (kind) => targets.value.filter((t) => t.kind === kind && match(t)).map(optionOf);
    const out = ['shop', 'category', 'page', 'app'].map((kind) => ({ key: kind, label: GROUP_LABELS[kind], options: byKind(kind), hint: null }));

    // 商品: 言葉を打った時は探した結果、パスの時は名前を引いたもの、空の時は案内だけ
    let products = [];
    let hint = null;

    if (text === '') {
        hint = '商品は、名前を入力すると探せます。';
    } else if (link) {
        products = [...known.value.values()].filter(match);
    } else {
        products = found.value;
        hint = searching.value ? '商品を探しています…' : foundMore.value ? '多いので一部だけ出しています。名前を詳しく入力してください。' : null;
    }

    out.push({ key: 'product', label: GROUP_LABELS.product, options: products.map(optionOf), hint });

    return out.filter((g) => g.options.length > 0 || g.hint);
});

const empty = computed(() => {
    if (targets.value === null) {
        return loadFailed.value ? '候補を読み込めませんでした。パスか URL をそのまま入力できます。' : null;
    }

    const text = query.value.trim();

    return text !== '' && !text.startsWith('/') && isLinkLike(text) ? null : '当てはまる行き先がありません。';
});

// 欄の下に出す、今の行き先の名前
const destination = computed(() => {
    const value = model.value;

    if (!value || problem.value !== null) {
        return null;
    }

    if (value.startsWith('/')) {
        const hit = findTarget(value, [...(targets.value ?? []), ...known.value.values()]);

        if (hit === null) {
            return { text: 'ショップ内のページ（一覧にないパス）', note: null };
        }

        const note = hit.status === 'draft' ? '下書きです。公開するまでショップでは開けません。' : hit.status === 'archived' ? '販売を終えた商品です。ショップでは開けません。' : null;

        return { text: `行き先: ${GROUP_LABELS[hit.kind]}「${hit.label}」`, note };
    }

    try {
        return { text: `ショップの外のページ（${new URL(value).hostname}）`, note: null };
    } catch {
        return null;
    }
});

watch(model, (value) => {
    if (value && value.startsWith('/')) {
        ensureTargets();
        resolveProduct(value);
    }
});

onMounted(() => {
    if (model.value && model.value.startsWith('/')) {
        ensureTargets();
        resolveProduct(model.value);
    }
});

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <AppField as="div" :label="spec.label" optional :hint="spec.help ?? '一覧から選ぶか、ショップ内のパス（/products など）か「https」で始まる URL を入力'" :error="shownError">
        <LinkCombobox
            v-model="model"
            :label="spec.label"
            :groups="groups"
            :empty="empty"
            :link-like="isLinkLike"
            :loading="targets === null && !loadFailed"
            :maxlength="LINK_MAX"
            :invalid="!!shownError"
            :describedby="destination ? describedId : null"
            :disabled="disabled"
            :test="test"
            @open="ensureTargets"
            @query="search"
        />
        <!-- 読み上げの通知の場所は最初から置いておく（中身が変わると読み上げる） -->
        <span :id="describedId" class="flex flex-col" aria-live="polite" :data-test="test ? `${test}-destination` : null">
            <template v-if="destination">
                <AppText as="span" size="xs">{{ destination.text }}</AppText>
                <AppText v-if="destination.note" as="span" size="xs" tone="soft">{{ destination.note }}</AppText>
            </template>
        </span>
    </AppField>
</template>
