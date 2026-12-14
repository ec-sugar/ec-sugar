// ページの編集の画面のセクションの形（ADR 0039 区切り 2）。サーバーの形と、編集の形（欄をそろえ、並べ替えのための鍵を付ける）の行き来。
// ThemePageEditorPage.vue から分けた（画面のファイルが 600 行を越えたため）

let serial = 0;

const emptyValues = (fields) => Object.fromEntries(Object.entries(fields ?? {}).map(([key, field]) => [key, field.type === 'categories' ? [] : null]));

// サーバーのセクションを、編集の形に
export function toLocal(section, schema) {
    const spec = schema[section.type] ?? { fields: {}, blocks: {} };

    return {
        key: section.id ?? `new-${++serial}`,
        id: section.id ?? null,
        type: section.type,
        pattern: section.pattern,
        hidden: section.hidden ?? false,
        values: { ...emptyValues(spec.fields), ...(section.values ?? {}) },
        items: (section.items ?? []).map((item) => ({ ...item })),
        blocks: (section.blocks ?? []).map((block) => ({
            key: `block-${++serial}`,
            type: block.type,
            values: { ...emptyValues(spec.blocks?.[block.type]?.fields), ...(block.values ?? {}) },
        })),
    };
}

// 足すセクション。テーマが見本（example・example_blocks）を宣言していれば、その値とブロックを入れる（写しにして、見本そのものは変えない）
export function fromExample(type, pattern, schema) {
    const spec = schema[type] ?? {};
    const example = JSON.parse(JSON.stringify({ values: spec.example?.values ?? {}, items: spec.example?.items ?? [], blocks: spec.example_blocks ?? [] }));

    return toLocal({ type, pattern, hidden: false, ...example }, schema);
}

// 送る形（鍵は送らない。ID の無いセクションは足したセクション）
export const toSent = (list) => list.map((s) => ({
    ...(s.id ? { id: s.id } : {}),
    type: s.type,
    pattern: s.pattern,
    hidden: s.hidden,
    values: s.values,
    items: s.items,
    blocks: s.blocks.map((b) => ({ type: b.type, values: b.values })),
}));

// 保存した形を覚えるとき、送った並びに答えの ID を写す（payload と同じく id を先頭に）
export const withIds = (list, ids) => list.map(({ id, ...rest }, i) => ({ id: ids[i] ?? id, ...rest }));
