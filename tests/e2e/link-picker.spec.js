import { expect, test } from './support/fixtures.js';

// セクションのリンクの欄: 行き先を一覧から選ぶ（キーボードでも）か、パス・URL をそのまま打つ。
// 選んだ・打った行き先の名前が欄の下に出て、自動の保存で下書きに入る。http・javascript: は保存の前に欄の下で知らせる

// 管理画面の API を、ログイン中の画面から呼ぶ（下ごしらえ）
async function call(page, method, path, body) {
    return page.evaluate(async ({ method, path, body }) => {
        const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.slice(11) ?? '');
        const response = await fetch(path, {
            method,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf },
            body: body ? JSON.stringify(body) : undefined,
        });

        return response.status;
    }, { method, path, body });
}

test('リンクの欄で行き先を一覧から選ぶ・打つと、名前が出て下書きに保存される', { tag: '@nightly' }, async ({ page, operator, makeTenant }) => {
    void operator;
    const tenant = makeTenant({ listings: 2, theme: 'sample' });

    await page.goto(`/tenants/${tenant.id}/theme`);
    expect(await call(page, 'POST', `/api/tenants/${tenant.id}/categories`, { name: 'コーヒー', slug: 'coffee' })).toBe(201);
    expect(await call(page, 'POST', `/api/tenants/${tenant.id}/shop-pages`, { title: '私たちについて', slug: 'about', in_nav: false })).toBe(201);
    await page.getByTestId('open-page-editor').click();
    await expect(page.getByRole('heading', { name: 'トップの編集' })).toBeVisible();

    // ヒーローの「左右」を足すと、見本の行き先（/products）の名前が欄の下に出る
    await page.getByTestId('add-section').click();
    await page.getByTestId('add-hero-split').click();
    const field = page.getByTestId('field-1-link');
    const destination = page.getByTestId('field-1-link-destination');
    const list = page.getByTestId('field-1-link-list');
    await expect(field).toHaveValue('/products');
    await expect(field).toHaveAttribute('role', 'combobox');
    await expect(destination).toHaveText('行き先: ショップのページ「すべての商品」');

    // キーボード: 名前を打って絞り、↓ で候補へ、Enter で選ぶ。焦点は欄に残り、一覧は閉じる
    await field.fill('コーヒー');
    await expect(field).toHaveAttribute('aria-expanded', 'true');
    await expect(list.getByRole('option')).toHaveCount(1);
    await field.press('ArrowDown');
    const active = await field.getAttribute('aria-activedescendant');
    await expect(page.locator(`[id="${active}"]`)).toHaveAttribute('data-path', '/categories/coffee');
    await field.press('Enter');
    await expect(field).toHaveValue('/categories/coffee');
    await expect(field).toHaveAttribute('aria-expanded', 'false');
    await expect(field).toBeFocused();
    await expect(destination).toHaveText('行き先: カテゴリ「コーヒー」');

    // 前の保存が済むのを待つ（送っている最中に変えた値は、今のページの編集の画面では保存されずに残ることがあるため）
    await expect(page.getByTestId('draft-state')).toHaveText('下書き（まだ公開していません）');

    // 商品は名前で探す。押して選ぶ
    await field.fill('商品 2');
    // 自動の保存で、選んだ商品のパスが送られて通るのを待つ
    const saved = page.waitForResponse((r) => r.request().method() === 'PUT' && r.url().includes('/pages/home/draft') && (r.request().postData() ?? '').includes('/products/'));
    await list.getByRole('option', { name: /商品 2/ }).click();
    expect((await saved).status()).toBe(200);
    await expect(field).toHaveValue(/^\/products\/[0-9a-z]{26}$/);
    await expect(destination).toHaveText('行き先: 商品「商品 2」');
    const productPath = await field.inputValue();
    await expect(page.getByTestId('draft-state')).toHaveText('下書き（まだ公開していません）');

    // 読み込み直しても値が残り、商品のパスにも名前が出る（サーバーに名前を聞く）
    await page.reload();
    await expect(page.getByTestId('section-row')).toHaveCount(6);
    await page.getByTestId('section-row').nth(1).getByTestId('section-select').click();
    await expect(field).toHaveValue(productPath);
    await expect(destination).toHaveText('行き先: 商品「商品 2」');

    // パスを打つと、頭の合う候補に絞る。下書きのページには印が付く。▼ のボタンでも開く。Esc で閉じる
    await field.fill('/pages/');
    await expect(list.getByRole('option')).toHaveCount(1);
    await expect(list.getByRole('option')).toContainText('私たちについて');
    await expect(list.getByRole('option')).toContainText('下書き');
    await field.press('Escape');
    await expect(field).toHaveAttribute('aria-expanded', 'false');
    await page.getByTestId('field-1-link-toggle').click();
    await expect(field).toHaveAttribute('aria-expanded', 'true');
    await field.press('Escape');

    // 打ったパスが一覧に当たれば名前が出る（下書きの注意も）
    await field.fill('/pages/about');
    await field.press('Tab');
    await expect(destination).toContainText('行き先: ページ「私たちについて」');
    await expect(destination).toContainText('下書きです。');

    // 外の URL もそのまま打てる
    await field.fill('https://example.com/coffee');
    await expect(destination).toHaveText('ショップの外のページ（example.com）');
    await expect(page.getByTestId('draft-state')).toHaveText('下書き（まだ公開していません）');

    // http と javascript: は保存の前に欄の下で知らせる（保存はサーバーも断る）
    await field.fill('http://example.com/');
    await expect(page.getByText('「http」で始まるリンクは使えません。')).toBeVisible();
    await expect(field).toHaveAttribute('aria-invalid', 'true');
    await field.fill('javascript:alert(1)');
    await expect(page.getByText('この形のリンクは使えません。')).toBeVisible();

    // 探す言葉のまま離れると、欄の文字は今の値に戻る（言葉を値にしない）
    await field.fill('/products');
    await field.press('Tab');
    await field.fill('まだ選んでいない言葉');
    await field.press('Tab');
    await expect(field).toHaveValue('/products');
});
