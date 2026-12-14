<script setup>
import { computed } from 'vue';
import AppText from '../ui/AppText.vue';
import AddSectionPicker from './AddSectionPicker.vue';
import PageSectionList from './PageSectionList.vue';

// 「全部の画面」の枠（ページの編集の画面の左の一覧の上と下に固定する）。
// お知らせバナー・ヘッダー・フッターのように、テーマの外枠がどの画面にも描くセクション（管理画面の API が種類の宣言に layout: top か bottom を付ける）。
// - 並べ替え・削除はしない（隠す・出す、値とブロックの編集はできる）。足せるのは、この位置のセクションでまだ無いものだけ（add を親へ）
// - トップでも自由なページでも同じに出る。保存は親の画面がトップの並びの区画として送る
const sections = defineModel('sections', { type: Array, required: true });
const selection = defineModel('selection', { type: Object, required: true });
const props = defineProps({
    schema: { type: Object, required: true },
    page: { type: Object, required: true },
    position: { type: String, required: true },
    // 誤りの道筋の頭と、この枠の最初のセクションが送る並びの何番目か
    base: { type: String, default: 'sections' },
    start: { type: Number, default: 0 },
    errors: { type: Object, default: () => ({}) },
    disabled: { type: Boolean, default: false },
    canAdd: { type: Boolean, default: false },
});
const emit = defineEmits(['add']);

const missing = computed(() => Object.entries(props.schema)
    .filter(([type, spec]) => spec.layout === props.position && !sections.value.some((s) => s.type === type))
    .map(([type]) => type));
const title = computed(() => (props.position === 'top' ? '全部の画面（上）' : '全部の画面（下）'));
</script>

<template>
    <section v-if="sections.length > 0 || (canAdd && missing.length > 0)" class="flex flex-col gap-2 rounded-lg bg-subtle p-2" :aria-label="title" :data-test="`layout-${position}`">
        <div class="flex flex-col gap-0.5 px-1">
            <AppText size="sm" tone="muted">{{ title }}</AppText>
            <AppText size="xs" tone="soft">どの画面にも同じものが表示されます。ここで編集すると、全部の画面に反映されます（並べ替えと削除はできません）。</AppText>
        </div>
        <PageSectionList
            v-if="sections.length > 0"
            v-model:sections="sections"
            v-model:selection="selection"
            :schema="schema"
            :movable="false"
            :disabled="disabled"
            :errors="errors"
            :base="base"
            :start="start"
            :label="title"
            :test="`layout-${position}-list`"
        />
        <AddSectionPicker
            v-if="canAdd && missing.length > 0"
            :schema="schema"
            :page="page"
            :sections="sections"
            :types="missing"
            :disabled="disabled"
            label="全部の画面のセクションを追加"
            hint="どの画面にも出るセクションです。押すと追加します。"
            :test="`add-layout-${position}`"
            @add="emit('add', $event)"
        />
    </section>
</template>
