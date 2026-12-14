// ボットの確認（Cloudflare Turnstile。ADR 0118）。店の申し込みの画面（/signup）だけが使う。
// 外のスクリプトを読むのは、サーバーがサイトキーを渡した時だけ（鍵を入れていない設置では何も読まない）。
// 読み込み先は決まった 1 つの URL だけで、Trusted Types の policy「turnstile」はその URL しか通さない
// （この policy と読み込み先を CSP が許すのは /signup の殻だけ。AdminSecurityHeaders::allowTurnstile）
const SCRIPT = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
let loading = null;

function scriptUrl() {
    if (!window.trustedTypes) {
        return SCRIPT;
    }

    const policy = window.trustedTypes.createPolicy('turnstile', {
        createScriptURL: (url) => {
            if (url !== SCRIPT) {
                throw new TypeError('許していないスクリプトです');
            }

            return url;
        },
    });

    return policy.createScriptURL(SCRIPT);
}

function load() {
    loading ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = scriptUrl();
        script.async = true;
        script.addEventListener('load', () => (window.turnstile ? resolve(window.turnstile) : reject(new Error('turnstile'))));
        script.addEventListener('error', () => reject(new Error('turnstile')));
        document.head.append(script);
    });

    return loading;
}

/**
 * 枠の中に確認の部品を出す。確認が済むたびに onToken(印)、切れた・失敗した時は onToken(null)
 *
 * @returns {Promise<{ reset: () => void, remove: () => void }>} reset は確認のやり直し（印は 1 回しか使えないので、送って断られた後に呼ぶ）、
 *   remove は部品の片付け（枠を画面から外す前に呼ぶ）
 */
export async function mountTurnstile(element, siteKey, onToken) {
    const turnstile = await load();
    const id = turnstile.render(element, {
        sitekey: siteKey,
        language: 'ja',
        callback: (token) => onToken(token),
        'expired-callback': () => onToken(null),
        'error-callback': () => onToken(null),
    });

    return {
        reset: () => {
            onToken(null);
            turnstile.reset(id);
        },
        remove: () => {
            onToken(null);
            turnstile.remove(id);
        },
    };
}
