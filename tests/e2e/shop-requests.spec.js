import { expect, test } from './support/fixtures.js';

// 管理画面から店を作る（ADR 0117）。運営のオーナーが「店の一覧」の「店を作る」で依頼を置き、店は queue の仕事が作る。
// ブラウザのテストのサーバーは 1 店舗の形（EC_SUGAR_SHOPS を渡さない。tests/e2e/env.js）なので、
//   - 本物のサーバーでは「店を作る」が出ないこと（API も shop_domain を null で返す）を見る
//   - 複数の店の形の画面の流れ（入力 → 本人確認 → 待っている → 作っている → できた → 店の一覧の読み直し）は、依頼の API だけを差し替えて見る
//     （依頼を置く・作る・上限・断る理由は PHP のテスト tests/Feature/Admin/ShopProvisioningTest.php が本物で見る）

test('1 店舗の形では、運営のオーナーにも店の一覧に「店を作る」が出ない（API も作れない形と答える）', async ({ page, operator, makeTenant }) => {
    void operator;
    const tenant = makeTenant();
    makeTenant();

    await page.goto('/tenants');
    await expect(page.getByTestId('tenant-row').filter({ hasText: tenant.id })).toHaveCount(1);
    await expect(page.getByTestId('shop-create-open')).toHaveCount(0);
    await expect(page.getByTestId('shop-create-form')).toHaveCount(0);

    const answer = await page.evaluate(async () => {
        const response = await fetch('/api/shop-requests', { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });

        return { status: response.status, body: await response.json() };
    });
    expect(answer.status).toBe(200);
    expect(answer.body.shop_domain).toBeNull();
});

test('複数の店の形では、運営のオーナーが「店を作る」で依頼を置くと「待っている」で一覧に出て、できると店の一覧を読み直す', async ({ page, operator, makeTenant }) => {
    void operator;
    makeTenant();
    makeTenant();

    const now = new Date().toISOString();
    // 前に作れなかった依頼（理由の HTML は文字として出る）
    const requests = [{
        id: '01kbz0000000000000000000a1',
        tenant_id: 'e2e-old',
        domain: 'e2e-old.example.test',
        name: '<img src=x onerror="window.__xss=1">前の店',
        owner_email: 'old@example.com',
        status: 'failed',
        failure: '<b>店を作れませんでした</b>（作りかけは片付けました）',
        created_at: now,
    }];
    let posts = 0;
    let sent = null;
    let polls = 0;

    await page.route('**/api/shop-requests', async (route) => {
        const request = route.request();

        if (request.method() === 'POST') {
            posts += 1;

            // 1 回目: サーバーの断り（Laravel の abort の形。「見せてよい文」の印が無い）。2 回目: 本人確認を求める。3 回目: 受け付ける
            if (posts === 1) {
                return route.fulfill({ status: 409, json: { message: '店を足せるのは複数の店の形だけです（テストの断り）。' } });
            }

            if (posts === 2) {
                return route.fulfill({ status: 423, json: { message: '本人確認が必要です。' } });
            }

            sent = request.postDataJSON();
            requests.unshift({
                id: '01kbz0000000000000000000b2',
                tenant_id: sent.id,
                domain: `${sent.label}.example.test`,
                name: sent.name,
                owner_email: sent.owner_email,
                status: 'queued',
                failure: null,
                created_at: now,
            });

            return route.fulfill({ status: 202, json: { shop_domain: 'example.test', requests } });
        }

        // 依頼を置いた後の読み直し: 1 回目は作っている、2 回目からできた
        if (sent !== null) {
            polls += 1;
            requests[0].status = polls === 1 ? 'creating' : 'created';
        }

        return route.fulfill({ json: { shop_domain: 'example.test', requests } });
    });

    await page.goto('/tenants');
    await expect(page.getByTestId('tenant-row').first()).toBeVisible();

    // 前の依頼: 作れなかった理由が文字のまま出る
    const old = page.getByTestId('shop-request-row').filter({ hasText: 'e2e-old' });
    await expect(old.getByTestId('shop-request-status')).toHaveText('作れなかった');
    await expect(old.getByTestId('shop-request-failure')).toHaveText('<b>店を作れませんでした</b>（作りかけは片付けました）');
    await expect(old).toContainText('<img src=x');

    // フォーム: アドレスの後ろにショップのドメイン。店の ID を入れると、アドレスにも同じ値が入る（自分で変えたらそのまま）
    await page.getByTestId('shop-create-open').click();
    const form = page.getByTestId('shop-create-form');
    await expect(form).toBeVisible();
    await expect(form.getByTestId('shop-create-domain')).toHaveText('.example.test');
    await form.getByTestId('shop-create-id').fill('e2e-new');
    await expect(form.getByTestId('shop-create-label')).toHaveValue('e2e-new');
    await form.getByTestId('shop-create-label').fill('newshop');
    await form.getByTestId('shop-create-id').fill('e2e-new2');
    await expect(form.getByTestId('shop-create-label')).toHaveValue('newshop');
    await form.getByTestId('shop-create-name').fill('新しい店');
    await form.getByTestId('shop-create-email').fill('new-owner@example.com');

    // サーバーが断った文は、そのまま文字で出る（フォームは残る）
    await form.getByTestId('shop-create-send').click();
    await expect(form.getByTestId('shop-create-error')).toHaveText('店を足せるのは複数の店の形だけです（テストの断り）。');
    await expect(form.getByTestId('shop-create-id')).toHaveValue('e2e-new2');

    // もう一度送ると本人確認を求められ、パスキーで確認すると受け付ける
    await form.getByTestId('shop-create-send').click();
    const dialog = page.getByRole('dialog', { name: '本人確認' });
    await expect(dialog).toBeVisible();
    await dialog.getByTestId('confirm-passkey').click();
    await dialog.getByTestId('confirm-continue').click();
    await expect(page.getByTestId('shop-create-message')).toHaveText('店を作り始めました。できたら店のオーナーに招待のメールが届きます。');
    expect(sent).toEqual({ id: 'e2e-new2', label: 'newshop', name: '新しい店', owner_email: 'new-owner@example.com' });
    await expect(page.getByTestId('shop-create-form')).toHaveCount(0);

    // 待っている → 作っている → できた（数秒ごとの読み直し）。できたら店の一覧を読み直し、依頼の行から店へ移れる
    const row = page.getByTestId('shop-request-row').filter({ hasText: 'e2e-new2' });
    await expect(row.getByTestId('shop-request-status')).toHaveText('待っている');
    await expect(row).toContainText('newshop.example.test');
    await expect(row.getByTestId('shop-request-status')).toHaveText('作っている', { timeout: 10_000 });
    // 店の一覧の表の読み直し（per_page=50。店の切り替えの読み直しとは別）
    const reload = page.waitForRequest((request) => {
        const url = new URL(request.url());

        return request.method() === 'GET' && url.pathname === '/api/tenants' && url.searchParams.get('per_page') === '50';
    });
    await expect(row.getByTestId('shop-request-status')).toHaveText('できた', { timeout: 10_000 });
    await reload;
    await expect(row.getByRole('link', { name: '新しい店' })).toHaveAttribute('href', '/tenants/e2e-new2');

    // できた後は読み直しを止める（読み直しの間隔の 3 秒より長く待っても増えない）
    const settled = polls;
    await page.waitForTimeout(4_000);
    expect(polls).toBe(settled);

    // 依頼の名前と理由の HTML は実行されない
    expect(await page.evaluate(() => window.__xss)).toBeUndefined();
});
