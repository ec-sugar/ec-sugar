// ページの編集の画面の「全部の画面」の枠のための手順。
// お知らせバナー・ヘッダー・フッターのように、テーマの外枠がどの画面にも描くセクションは、管理画面の API が種類の宣言に
// layout（top か bottom）を付けて出す。編集の画面はこれを左の一覧の上（top）と下（bottom）の枠に固定して出す。
// - トップ（home）: 枠のセクションもトップの並びの区画なので、送る並びは [上の枠, 本文, 下の枠] の 1 つ（道筋は sections.{何番目}）
// - 自由なページ: 本文は sections、枠はトップの並びの区画として layout で送る（道筋は layout.{何番目}。上の枠が先）

export const LISTS = ['top', 'body', 'bottom'];

export const layoutOf = (schema, type) => schema[type]?.layout ?? null;

// トップの並びを、上の枠・本文・下の枠に分ける（並びの中の順のまま）
export function split(list, schema) {
    return {
        top: list.filter((s) => layoutOf(schema, s.type) === 'top'),
        body: list.filter((s) => layoutOf(schema, s.type) === null),
        bottom: list.filter((s) => layoutOf(schema, s.type) === 'bottom'),
    };
}

// その一覧のセクションを送るときの道筋の頭
export const baseOf = (list, free) => (free && list !== 'body' ? 'layout' : 'sections');

// その一覧の最初のセクションが、送る並びの何番目か
export function startOf(lists, list, free) {
    if (free) {
        return list === 'bottom' ? lists.top.length : 0;
    }

    return { top: 0, body: lists.top.length, bottom: lists.top.length + lists.body.length }[list];
}

// 鍵（key）のセクションの場所: { list, index, base, at }（at は送る並びの何番目か。誤りの道筋と欄の印に使う）。無ければ null
export function locate(lists, key, free) {
    for (const list of LISTS) {
        const index = lists[list].findIndex((s) => s.key === key);

        if (index >= 0) {
            return { list, index, base: baseOf(list, free), at: startOf(lists, list, free) + index };
        }
    }

    return null;
}

// 本文にセクションを足す位置（選んでいるセクションの後ろ。上の枠を選んでいれば本文の先頭、下の枠か何も選んでいなければ最後）
export function insertAt(place, body) {
    if (place === null || place.list === 'bottom') {
        return body.length;
    }

    return place.list === 'top' ? 0 : place.index + 1;
}

// セクションの試し見の位置。枠（プレビューの iframe）の中には保存してあるセクションしか無いので、
// 位置は「前にあるセクションの ID（近い順）」と「後ろにあるセクションの ID（近い順）」で伝える（隠したセクション・まだ保存していないセクションは
// 枠の中に無いので、枠の中の部品が見つかるものを使う）。「全部の画面」の枠のセクションはページの中に描かないので、本文だけで数える
export function trialAt(trying, place, body) {
    const at = insertAt(place, body);
    const ids = (list) => list.filter((s) => s.id && !s.hidden).map((s) => s.id);

    return { ...trying, after: ids(body.slice(0, at)).reverse(), before: ids(body.slice(at)) };
}

// 保存の答えの枠のセクション（layout）から、ID の無い（足したばかりの）枠のセクションへ ID を写す。
// 枠のセクションは種類ごとに 1 つなので、種類で突き合わせる
export function copyLayoutIds(rows, saved) {
    const taken = new Set(rows.map((s) => s.id).filter(Boolean));

    for (const row of rows.filter((s) => !s.id)) {
        const match = saved.find((s) => s.type === row.type && !taken.has(s.id));

        if (match) {
            row.id = match.id;
            taken.add(match.id);
        }
    }
}
