import { api } from './api.js';

// セクションのリンクの欄の行き先。候補はサーバーの GET …/link-targets（読むだけ）。
// 保存する値は今のリンクの決まりのまま（店の中のパスか https の URL。サーバーの SectionValues::safeLink が確認する）。
// ここの形の確認は、打っている間に先に知らせるためだけ（守るのはサーバー）。

export const LINK_MAX = 500;

// サーバーと同じ形（SectionValues の INTERNAL_PATH・EXTERNAL_URL）
const INTERNAL_PATH = /^\/(?![/\\])[A-Za-z0-9\-._~/%?=&#+]*$/;
const EXTERNAL_URL = /^https:\/\/[A-Za-z0-9\-._~:/?#[\]@!$&()*+,;=%]+$/;
const SCHEME = /^[a-z][a-z0-9+.-]*:/i;
const PRODUCT_PATH = /^\/products\/[0-9A-Za-z]{26}$/;

export const GROUP_LABELS = { shop: 'ショップのページ', category: 'カテゴリ', page: 'ページ', app: 'App', product: '商品' };
const STATUS_NOTES = { draft: '下書き', archived: '販売終了' };

// 打った文字がリンク（/ で始まるパスか、https: などの書き出し）か。違えば一覧を探す言葉として扱う
export function isLinkLike(text) {
    return text.startsWith('/') || SCHEME.test(text);
}

// 保存の前に先に知らせる誤り（無ければ null）。決まりはサーバーと同じ
export function linkProblem(value) {
    if (value === null || value === '') {
        return null;
    }

    const link = value.trim();

    if (value.length > LINK_MAX) {
        return `リンクは ${LINK_MAX} 文字までです。`;
    }

    if (link.startsWith('/')) {
        if (link.startsWith('//') || link.startsWith('/\\')) {
            return '「//」で始まるパスは使えません。ショップ内のページは「/products」のように「/」1 つから入力してください。';
        }

        return INTERNAL_PATH.test(link) ? null : 'パスに使えない文字（空白・日本語など）が入っています。一覧から選ぶか、英数字と - _ . / で入力してください。';
    }

    if (/^http:/i.test(link)) {
        return '「http」で始まるリンクは使えません。「https」で始まる URL にしてください。';
    }

    if (!/^https:/i.test(link)) {
        return SCHEME.test(link)
            ? 'この形のリンクは使えません。ショップ内のページ（「/」で始まるパス）か、「https」で始まる URL にしてください。'
            : '一覧から選ぶか、ショップ内のページ（「/」で始まるパス）か、「https」で始まる URL を入力してください。';
    }

    let url = null;

    try {
        url = new URL(link);
    } catch {
        url = null;
    }

    if (url === null || url.protocol !== 'https:' || url.hostname === '' || url.username !== '' || url.password !== '' || !/^https:\/\//.test(link) || !EXTERNAL_URL.test(link)) {
        return 'URL の形が正しくありません。「https」で始まり、ドメインの名前のある形で入力してください（空白・日本語・利用者名つきの URL は使えません）。';
    }

    return null;
}

// 言葉をそろえて比べる（全角と半角・大文字と小文字）
export function normalize(text) {
    return text.normalize('NFKC').toLowerCase();
}

// 1 つの候補を、部品に渡す形に（{ path, label, note, depth }）
export function optionOf(target) {
    const notes = [];

    if (target.kind === 'app' && target.app && target.app !== target.label) {
        notes.push(`App「${target.app}」`);
    }

    if (STATUS_NOTES[target.status]) {
        notes.push(STATUS_NOTES[target.status]);
    }

    return { path: target.path, label: target.label, note: notes.join('・') || null, depth: target.depth ?? 0, kind: target.kind, status: target.status ?? null };
}

// 値（パス）に当たる候補。商品の ID は大文字と小文字を区別しない
export function findTarget(value, targets) {
    if (!value) {
        return null;
    }

    const key = PRODUCT_PATH.test(value) ? value.toLowerCase() : value;

    return targets.find((t) => t.path === key) ?? null;
}

export function isProductPath(value) {
    return typeof value === 'string' && PRODUCT_PATH.test(value);
}

// 店ごとの候補（商品を除く）。同じ画面の欄どうしで 1 回の読み込みを分け合い、少し経ったら読み直す
const CACHE_MS = 30 * 1000;
const cache = new Map();

export function loadLinkTargets(tenant) {
    const hit = cache.get(tenant);

    if (hit && Date.now() - hit.at < CACHE_MS) {
        return hit.promise;
    }

    const promise = api('GET', `/api/tenants/${encodeURIComponent(tenant)}/link-targets`);
    cache.set(tenant, { at: Date.now(), promise });
    // 読めなかったら次はまた読みに行く
    promise.catch(() => cache.delete(tenant));

    return promise;
}

// 商品を名前で探す・打った商品のパスの名前を引く
export function findProducts(tenant, { q = null, path = null } = {}) {
    const query = new URLSearchParams();

    if (q) {
        query.set('q', q);
    }

    if (path) {
        query.set('path', path);
    }

    return api('GET', `/api/tenants/${encodeURIComponent(tenant)}/link-targets?${query.toString()}`);
}
