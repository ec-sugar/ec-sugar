// パスキーの登録トークンを、画面から画面へメモリの中だけで渡す（ADR 0116）。
// 招待を受けた画面（/invite）がサーバーから受け取った登録トークンを、登録の画面（/enroll）へ渡すため。
// URL（断片の # も）・履歴・ブラウザの保存領域に置かない。読んだら消す（1 回だけ）
let handed = null;

export function handEnrollmentToken(token) {
    handed = typeof token === 'string' && /^[0-9a-f]{64}$/.test(token) ? token : null;
}

export function takeEnrollmentToken() {
    const token = handed;
    handed = null;

    return token;
}
