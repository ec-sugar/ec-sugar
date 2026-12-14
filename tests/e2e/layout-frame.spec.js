import { expect, test } from './support/fixtures.js';
import { port } from './env.js';

// 「全部の画面」の枠。お知らせバナー・フッターのように、テーマの外枠がどの画面にも描くセクションは、
// ページの編集の画面の左の一覧の上と下に固定して出る（並べ替え・削除は出さない）。自由なページの編集の画面にも同じ枠が出て、
// 直した値はトップの下書きに入り、自由なページから公開するとトップにも出る

const storefront = (tenant, path = '/') => `http://${tenant.id}.localhost:${port}${path}`;

test('全部の画面の枠が上と下に固定され、自由なページで直した値がトップにも出る', async ({ page, operator, makeTenant }) => {
    void operator;
    const tenant = makeTenant({ listings: 1, theme: 'default' });

    // トップの編集: 上の枠にお知らせバナーとヘッダー、下の枠にフッター。本文の一覧には入らない
    await page.goto(`/tenants/${tenant.id}/theme`);
    await page.getByTestId('open-page-editor').click();
    await expect(page.getByRole('heading', { name: 'トップの編集' })).toBeVisible();
    const top = page.getByTestId('layout-top');
    const bottom = page.getByTestId('layout-bottom');
    await expect(top.getByTestId('section-row')).toHaveCount(2);
    await expect(top.getByTestId('section-row').nth(0)).toHaveAttribute('data-section-type', 'announcement');
    await expect(top.getByTestId('section-row').nth(1)).toHaveAttribute('data-section-type', 'header');
    await expect(bottom.getByTestId('section-row')).toHaveAttribute('data-section-type', 'footer');
    await expect(page.getByTestId('section-list').locator('[data-section-type="announcement"], [data-section-type="header"], [data-section-type="footer"]')).toHaveCount(0);
    // 枠の行には並べ替えのボタンが無く、選んでも削除のボタンは出ない（非表示にはできる）
    await expect(top.locator('[data-move]')).toHaveCount(0);
    await expect(bottom.locator('[data-move]')).toHaveCount(0);
    await bottom.getByTestId('section-select').click();
    await expect(page.getByTestId('layout-note')).toBeVisible();
    await expect(page.getByTestId('remove-section')).toHaveCount(0);
    await expect(bottom.getByTestId('section-hide')).toBeEnabled();
    // 本文の「＋ セクションを追加」には枠のセクションが無い。どちらももうあるので、枠に足すボタンも出ない
    await page.getByTestId('add-section').click();
    await expect(page.getByTestId('add-hero-default')).toBeVisible();
    await expect(page.getByTestId('add-announcement-default')).toHaveCount(0);
    await expect(page.getByTestId('add-header-default')).toHaveCount(0);
    await expect(page.getByTestId('add-layout-top')).toHaveCount(0);
    if (process.env.E2E_SCREENSHOTS) {
        await page.screenshot({ path: 'test-results/screens/layout-frame-home.png', fullPage: true });
    }

    // 自由なページを作って編集の画面へ
    await page.goto(`/tenants/${tenant.id}/pages`);
    await page.getByTestId('page-title').fill('私たちについて');
    await page.getByTestId('page-slug').fill('about');
    await page.getByTestId('add-page').click();
    await page.locator('[data-test="page-row"][data-page-slug="about"]').getByTestId('edit-page-content').click();
    await expect(page.getByRole('heading', { name: '私たちについての編集' })).toBeVisible();

    // 同じ枠が出る。お知らせを直し、フッターのパターンを替えると、少し待って自動で保存し、このページのプレビューにも出る
    await expect(page.getByTestId('section-list').getByTestId('section-row')).toHaveCount(1);
    await top.locator('[data-section-type="announcement"]').getByTestId('section-select').click();
    await page.getByTestId('field-0-text').fill('全部の画面のお知らせ');
    await bottom.getByTestId('section-select').click();
    await page.getByTestId('pattern-line').check();
    const preview = page.frameLocator('[data-test="page-preview"]');
    await expect(preview.getByTestId('announcement')).toHaveText('全部の画面のお知らせ');
    await expect(preview.getByTestId('footer')).toHaveAttribute('data-pattern', 'line');
    await expect(page.getByTestId('draft-state')).toHaveText('下書き（まだ公開していません）');
    if (process.env.E2E_SCREENSHOTS) {
        await page.screenshot({ path: 'test-results/screens/layout-frame-free-page.png', fullPage: true });
    }

    // このページから公開すると、トップにもこのページにも出る
    await page.getByTestId('publish-page').click();
    await page.getByTestId('confirm-publish-page').click();
    await expect(page.getByRole('status').filter({ hasText: '公開しました' })).toBeVisible();
    const shop = await page.context().newPage();
    for (const path of ['/', '/pages/about']) {
        await shop.goto(storefront(tenant, path));
        await expect(shop.getByTestId('announcement')).toHaveText('全部の画面のお知らせ');
        await expect(shop.getByTestId('footer')).toHaveAttribute('data-pattern', 'line');
    }
    await shop.close();

    // トップの編集の画面にも、直した値が下書きとして入っている
    await page.goto(`/tenants/${tenant.id}/theme/pages/home?theme=default`);
    await expect(page.getByRole('heading', { name: 'トップの編集' })).toBeVisible();
    await top.locator('[data-section-type="announcement"]').getByTestId('section-select').click();
    await expect(page.getByTestId('field-0-text')).toHaveValue('全部の画面のお知らせ');
});
