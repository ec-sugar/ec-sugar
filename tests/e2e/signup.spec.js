import { expect, test } from './support/fixtures.js';

// ショップの申し込み（SaaS の区切り 4、ADR 0118）。誰でも開ける /signup。
// ブラウザのテストのサーバーは申し込みを受け付けていない（既定。ADMIN_SIGNUP を渡さない・1 店舗の形）ので、
//   - 本物のサーバーでは「受け付けていません」と出て、API も 404 で断ることを見る
//   - 受け付けているサーバーの画面の流れ（メール → 確認コード → 名前とアドレス → 用意している → できた）は、申し込みの API だけを差し替えて見る
//     （コードの確かめ・1 つのメールで 1 店・上限・ボットの確認は PHP のテスト tests/Feature/Admin/ShopSignupTest.php が本物で見る）

test('申し込みを受け付けていないサーバーでは、/signup に断りが出て、API も応えない', async ({ page }) => {
    await page.goto('/signup');
    await expect(page.getByTestId('signup-closed')).toHaveText('このサーバーでは、ショップの申し込みを受け付けていません。');
    await expect(page.getByTestId('signup-email-form')).toHaveCount(0);

    const answer = await page.evaluate(async () => {
        const token = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
        const response = await fetch('/auth/signup/start', {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': token },
            body: JSON.stringify({ email: 'someone@example.com' }),
        });

        return response.status;
    });
    expect(answer).toBe(404);

    // 申し込みの画面から出る時は、文書ごと読み直す（ボットの確認のために緩めた CSP の文書を、ログインの後の管理画面に持ち込まない）
    await page.evaluate(() => {
        window.signupDocument = true;
    });
    await page.getByRole('link', { name: 'ログイン' }).click();
    await page.waitForURL('**/login');
    expect(await page.evaluate(() => window.signupDocument === undefined)).toBe(true);
});

test('受け付けているサーバーでは、メール → 確認コード → 名前とアドレスの順に進み、できたら招待のメールを案内する', async ({ page }) => {
    const who = { signup: '01kbz0000000000000000000s1', token: 'a'.repeat(64) };
    const sent = [];
    let verifies = 0;
    let shops = 0;
    let polls = 0;

    await page.route('**/auth/signup', (route) => route.fulfill({ json: { enabled: true, shop_domain: 'example.test', turnstile_site_key: null, terms_url: 'https://example.test/terms' } }));
    await page.route('**/auth/signup/start', (route) => {
        sent.push(['start', route.request().postDataJSON()]);

        return route.fulfill({ status: 202, json: who });
    });
    await page.route('**/auth/signup/verify', (route) => {
        verifies += 1;
        sent.push(['verify', route.request().postDataJSON()]);

        // 1 回目は断る（サーバーの文は文字として出る）
        return verifies === 1
            ? route.fulfill({ status: 409, json: { message: 'x', user_message: '<b>確認コードが違う</b>か、期限が切れています。' } })
            : route.fulfill({ json: { step: 'shop' } });
    });
    await page.route('**/auth/signup/shop', (route) => {
        shops += 1;
        sent.push(['shop', route.request().postDataJSON()]);

        return shops === 1
            ? route.fulfill({ status: 409, json: { message: 'x', user_message: 'このアドレスはもう使われています。ほかの名前をお選びください' } })
            : route.fulfill({ status: 202, json: { step: 'queued', domain: 'my-shop-2.example.test' } });
    });
    await page.route('**/auth/signup/status', (route) => {
        polls += 1;

        return route.fulfill({ json: { step: 'created', domain: 'my-shop-2.example.test', failure: null } });
    });

    await page.goto('/signup');
    await expect(page.getByTestId('signup-step')).toHaveText('ステップ 1 / 3');
    // ボットの確認の鍵が無いサーバーでは、部品を出さず、外のスクリプトも読まない
    await expect(page.getByTestId('signup-bot')).toHaveCount(0);
    await expect(page.getByTestId('signup-start')).toBeDisabled();
    await page.getByTestId('signup-email').fill(' Tenshu@example.com ');
    await page.getByTestId('signup-start').click();

    // 確認コード: 断りはそのまま文字で出て、入れ直せる
    await expect(page.getByTestId('signup-step')).toHaveText('ステップ 2 / 3');
    await page.getByTestId('signup-code').fill('000000');
    await page.getByTestId('signup-verify').click();
    await expect(page.getByTestId('signup-error')).toHaveText('<b>確認コードが違う</b>か、期限が切れています。');
    await page.getByTestId('signup-code').fill('123 456');
    await page.getByTestId('signup-verify').click();

    // 名前とアドレス: 規約に同意するまで押せない。アドレスは小文字にして送る
    await expect(page.getByTestId('signup-step')).toHaveText('ステップ 3 / 3');
    await page.getByTestId('signup-name').fill('はじめての店');
    await page.getByTestId('signup-label').fill('My-Shop');
    await expect(page.getByTestId('signup-shop-form')).toContainText('my-shop.example.test');
    await expect(page.getByTestId('signup-ask')).toBeDisabled();
    await page.getByTestId('signup-terms').check();
    await page.getByTestId('signup-ask').click();
    await expect(page.getByTestId('signup-error')).toHaveText('このアドレスはもう使われています。ほかの名前をお選びください');
    await page.getByTestId('signup-label').fill('my-shop-2');
    await page.getByTestId('signup-ask').click();

    // 用意している間は待ち、できたら招待のメールを案内する
    await expect(page.getByTestId('signup-waiting')).toBeVisible();
    await expect(page.getByTestId('signup-created')).toBeVisible({ timeout: 15_000 });
    await expect(page.getByTestId('signup-created')).toContainText('my-shop-2.example.test');
    await expect(page.getByTestId('signup-created')).toContainText('Tenshu@example.com');
    expect(polls).toBeGreaterThan(0);

    // 送ったもの: 申し込みの ID と印は、始めた時の答えをそのまま使う
    expect(sent).toEqual([
        ['start', { email: 'Tenshu@example.com' }],
        ['verify', { ...who, code: '000000' }],
        ['verify', { ...who, code: '123 456' }],
        ['shop', { ...who, name: 'はじめての店', label: 'my-shop', terms: true }],
        ['shop', { ...who, name: 'はじめての店', label: 'my-shop-2', terms: true }],
    ]);
    // 申し込みの ID と印を URL に載せない
    expect(page.url()).not.toContain(who.token);
    expect(page.url()).not.toContain(who.signup);
});
