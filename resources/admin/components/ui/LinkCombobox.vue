<script setup>
import { computed, nextTick, ref, useId, watch } from 'vue';
import AppIcon from './AppIcon.vue';
import { CONTROL } from './controlClasses.js';

// 一覧から選ぶか、そのまま打つかの入力欄（コンボボックス。リンクの欄）。
// - 打った文字が「リンクの形」（linkLike が真。/ で始まるパスや https: など）ならそのまま値にし、そうでなければ一覧を探す言葉にする
//   （値は変えない。選ばずに離れると、欄の文字を今の値に戻す）。どちらの時も query で親に知らせ、親が候補を絞って groups で渡す
// - 候補を選ぶと、その path が値になる。キーボードは ↓ ↑ で候補を動き（一覧が閉じていれば開く）、Enter で選び、Esc で閉じる。
//   Alt + ↓ で開くだけ。焦点は欄に残し、今の候補は aria-activedescendant で読み上げに伝える（WAI-ARIA のコンボボックスの形）
// - 横の ▼ のボタンで一覧を開き閉じする（Tab の順には入れない。欄から ↓ で同じことができる）
// - 一覧は欄の下に開く（画面の上に浮かせない。狭い列でも切れない）
const model = defineModel({ type: [String, null], default: null });
const props = defineProps({
    // 欄の名前（読み上げ。見た目の名前は外の AppField）
    label: { type: String, required: true },
    // [{ key, label, options: [{ path, label, note, depth }], hint }]（hint は候補でない一言。商品を探す案内など）
    groups: { type: Array, default: () => [] },
    // 候補が 1 つも無い時の一言（null なら一覧を開かない）
    empty: { type: String, default: null },
    // 打った文字をリンクとして扱うか（親が決める）
    linkLike: { type: Function, required: true },
    loading: { type: Boolean, default: false },
    maxlength: { type: Number, default: null },
    invalid: { type: Boolean, default: false },
    describedby: { type: String, default: null },
    disabled: { type: Boolean, default: false },
    test: { type: String, default: null },
});
const emit = defineEmits(['query', 'open']);

const id = useId();
const listId = `${id}-list`;
const input = ref(null);
const list = ref(null);
const text = ref(model.value ?? '');
const open = ref(false);
const active = ref(-1);
const editing = ref(false);

// 候補を 1 列に（キーボードで動く順）。id はこの欄の中だけの番号
const groupsWithIds = computed(() => {
    let index = 0;

    return props.groups.map((group, g) => ({
        ...group,
        headingId: `${id}-g${g}`,
        options: group.options.map((option, i) => ({ ...option, id: `${id}-o${g}-${i}`, index: index++ })),
    }));
});
const flat = computed(() => groupsWithIds.value.flatMap((group) => group.options));
const shown = computed(() => open.value && (flat.value.length > 0 || props.groups.some((g) => g.hint) || props.empty !== null || props.loading));
const activeId = computed(() => (shown.value && active.value >= 0 ? flat.value[active.value]?.id ?? null : null));
const summary = computed(() => {
    if (!shown.value) {
        return '';
    }

    return props.loading ? '候補を読み込んでいます' : `候補が ${flat.value.length} 件あります`;
});

// 外から値が変わったら（読み込み直し・ほかの操作）、打っている途中でなければ欄の文字も合わせる
watch(model, (value) => {
    if (!editing.value) {
        text.value = value ?? '';
    }
});

// 候補が変わったら、今の候補を外す（消えた候補を指したままにしない）
watch(flat, () => {
    if (active.value >= flat.value.length) {
        active.value = -1;
    }
});

function show() {
    if (!open.value) {
        open.value = true;
        emit('open');
    }
}

function onInput(event) {
    editing.value = true;
    text.value = event.target.value;
    active.value = -1;
    show();

    if (text.value === '') {
        model.value = null;
    } else if (props.linkLike(text.value)) {
        model.value = text.value;
    }

    emit('query', text.value);
}

function move(step) {
    show();

    const count = flat.value.length;

    if (count === 0) {
        return;
    }

    active.value = active.value < 0 ? (step > 0 ? 0 : count - 1) : (active.value + step + count) % count;
    nextTick(() => list.value?.querySelector(`[id="${activeId.value}"]`)?.scrollIntoView({ block: 'nearest' }));
}

function choose(option) {
    model.value = option.path;
    text.value = option.path;
    editing.value = false;
    open.value = false;
    active.value = -1;
    emit('query', '');
}

// 探す言葉のまま離れたら、欄の文字を今の値に戻す（言葉を値にしない）
function settle() {
    if (text.value !== '' && !props.linkLike(text.value)) {
        text.value = model.value ?? '';
        emit('query', '');
    }

    editing.value = false;
    open.value = false;
    active.value = -1;
}

function onKeydown(event) {
    if (event.key === 'ArrowDown') {
        event.preventDefault();

        if (event.altKey) {
            show();
        } else {
            move(1);
        }
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        move(-1);
    } else if (event.key === 'Enter') {
        // 開いた一覧の候補を選ぶ。フォームを送らない
        if (shown.value && active.value >= 0) {
            event.preventDefault();
            choose(flat.value[active.value]);
        }
    } else if (event.key === 'Escape') {
        if (shown.value) {
            event.preventDefault();
            event.stopPropagation();
            open.value = false;
            active.value = -1;
        }
    }
}

function toggle() {
    if (props.disabled) {
        return;
    }

    if (shown.value) {
        open.value = false;
    } else {
        emit('query', props.linkLike(text.value) ? '' : text.value);
        show();
    }

    input.value?.focus();
}
</script>

<template>
    <div class="flex flex-col gap-1.5">
        <div class="relative">
            <input
                ref="input"
                :value="text"
                type="text"
                role="combobox"
                inputmode="url"
                autocomplete="off"
                spellcheck="false"
                aria-autocomplete="list"
                :aria-label="label"
                :aria-expanded="shown ? 'true' : 'false'"
                :aria-controls="listId"
                :aria-activedescendant="activeId ?? undefined"
                :aria-describedby="describedby ?? undefined"
                :aria-invalid="invalid ? 'true' : undefined"
                :maxlength="maxlength ?? undefined"
                :disabled="disabled"
                :data-test="test"
                :class="[CONTROL, 'h-10 pr-10']"
                @input="onInput"
                @keydown="onKeydown"
                @blur="settle"
            >
            <!-- 押しても欄の焦点を外さない（mousedown を止める）。読み上げの人は欄の ↓ で開く -->
            <button
                type="button"
                tabindex="-1"
                :aria-label="`${label}の一覧を${shown ? '閉じる' : '開く'}`"
                :aria-expanded="shown ? 'true' : 'false'"
                :aria-controls="listId"
                :disabled="disabled"
                :data-test="test ? `${test}-toggle` : null"
                class="absolute inset-y-0 right-0 flex w-10 items-center justify-center rounded-r-lg text-ink-soft hover:text-ink disabled:opacity-60"
                @mousedown.prevent
                @click="toggle"
            >
                <AppIcon :name="shown ? 'chevron-up' : 'chevron-down'" :size="16" />
            </button>
        </div>
        <!-- 一覧の枠。候補の並び（listbox）の中には候補と見出しだけを置き、読み込み中・0 件の一言は外に置く -->
        <div v-show="shown" ref="list" class="max-h-72 overflow-y-auto rounded-lg bg-surface py-1 ring-1 ring-line-strong" :data-test="test ? `${test}-list` : null" @mousedown.prevent>
            <div :id="listId" role="listbox" :aria-label="`${label}の候補`">
                <template v-for="group in groupsWithIds" :key="group.key">
                    <ul v-if="group.options.length > 0 || group.hint" role="group" :aria-labelledby="group.headingId" class="flex flex-col py-1">
                        <li :id="group.headingId" role="presentation" class="px-3 pb-1 pt-1.5 text-[11px] font-bold text-ink-soft">{{ group.label }}</li>
                        <li
                            v-for="option in group.options"
                            :id="option.id"
                            :key="option.id"
                            role="option"
                            :aria-selected="option.path === model ? 'true' : 'false'"
                            :data-test="test ? `${test}-option` : null"
                            :data-path="option.path"
                            :class="[
                                'flex cursor-pointer items-baseline gap-2 py-1.5 pr-3 text-sm text-ink',
                                option.depth === 1 ? 'pl-7' : option.depth >= 2 ? 'pl-11' : 'pl-3',
                                option.index === active ? 'bg-hover' : 'hover:bg-hover',
                            ]"
                            @click="choose(option)"
                        >
                            <span class="flex min-w-0 grow flex-col">
                                <span class="flex flex-wrap items-baseline gap-x-2">
                                    <span :class="option.path === model ? 'font-bold' : ''">{{ option.label }}</span>
                                    <span v-if="option.note" class="text-xs text-ink-soft">{{ option.note }}</span>
                                </span>
                                <span class="truncate font-mono text-xs text-ink-soft">{{ option.path }}</span>
                            </span>
                            <AppIcon v-if="option.path === model" name="check" :size="14" class="shrink-0 text-accent" />
                        </li>
                        <li v-if="group.hint" role="presentation" class="px-3 py-1.5 text-xs text-ink-soft">{{ group.hint }}</li>
                    </ul>
                </template>
            </div>
            <p v-if="loading" class="px-3 py-1.5 text-xs text-ink-soft">読み込んでいます…</p>
            <p v-else-if="flat.length === 0 && empty" class="px-3 py-1.5 text-xs text-ink-soft" data-test="link-empty">{{ empty }}</p>
        </div>
        <span class="sr-only" role="status">{{ summary }}</span>
    </div>
</template>
