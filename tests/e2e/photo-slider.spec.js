import { expect, test } from './support/fixtures.js';
import { port } from './env.js';

// 商品の写真のスライダー（核の部品 <x-storefront::photo-slider>。ADR 0028 の 4）。
// スマホの幅では横に送る（前後のボタン・点・左右のキー）。JS が無くても横のスクロールで全部の写真に届く。種類を選んで写真が替わると、その写真へ送る。
// 動きそのものは確かめない（場面は「動きを減らす」で走る。playwright.config.js）。CSP と Trusted Types の違反の見張りは全場面に自動で掛かる。
// 写真が 3 枚あり、色ごとに写真のある商品は、入れたときのサンプルの「帆布のトートバッグ」

const storefront = (tenant, path = '/') => `http://${tenant.id}.localhost:${port}${path}`;

async function openTote(page, tenant) {
    await page.goto(storefront(tenant, '/products'));
    await page.getByTestId('product-card').filter({ hasText: '帆布のトートバッグ' }).first().click();
    await expect(page.getByTestId('product-title')).toContainText('帆布のトートバッグ');

    return page.getByTestId('product-photos');
}

test('写真のスライダー: スマホの幅で前後のボタン・点・キーで送り、種類を選ぶとその写真へ戻る', async ({ page, makeTenant }) => {
    const tenant = makeTenant({ samples: true });
    await page.setViewportSize({ width: 390, height: 844 });

    const photos = await openTote(page, tenant);
    const count = photos.locator('[data-photo-slider-count]');
    const total = await photos.locator('[data-photo-slider-slide]').count();
    expect(total).toBeGreaterThanOrEqual(3);

    // JS が動くとボタンと点が出る。最初は 1 枚目で、前へは押せない
    await expect(photos).toHaveAttribute('data-photo-slider-ready', '');
    await expect(photos).toHaveAttribute('aria-roledescription', 'カルーセル');
    await expect(count).toHaveText(`1 / ${total}`);
    await expect(photos.getByRole('button', { name: '前の写真' })).toHaveAttribute('aria-disabled', 'true');

    await photos.getByRole('button', { name: '次の写真' }).click();
    await expect(count).toHaveText(`2 / ${total}`);
    await expect(photos.getByRole('button', { name: '2 枚目の写真' })).toHaveAttribute('aria-current', 'true');
    await expect(photos.getByRole('status')).toHaveText(`${total} 枚中 2 枚目`);

    // キー: 右・最後・左・最初
    await photos.locator('[data-photo-slider-track]').focus();
    await page.keyboard.press('ArrowRight');
    await expect(count).toHaveText(`3 / ${total}`);
    await page.keyboard.press('End');
    await expect(count).toHaveText(`${total} / ${total}`);
    await expect(photos.getByRole('button', { name: '次の写真' })).toHaveAttribute('aria-disabled', 'true');
    await page.keyboard.press('Home');
    await expect(count).toHaveText(`1 / ${total}`);

    // 3 枚目を見ている時に色を選ぶと、1 枚目（種類の写真）が替わり、そこへ戻る
    await photos.getByRole('button', { name: '3 枚目の写真' }).click();
    await expect(count).toHaveText(`3 / ${total}`);
    const first = photos.locator('img[data-variant-photo]');
    const before = await first.getAttribute('src');
    await page.getByTestId('variant-picker').getByRole('button', { name: '墨' }).click();
    await expect(first).not.toHaveAttribute('src', before);
    await expect(count).toHaveText(`1 / ${total}`);
    await expect(first).toHaveAttribute('alt', '墨色の帆布のトートバッグ');
});

test('写真のスライダー: JS が無くても横のスクロールで最後の写真まで届き、パソコンの幅では縦に並ぶ', { tag: '@nightly' }, async ({ browser, page, makeTenant }) => {
    const tenant = makeTenant({ samples: true });
    const context = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 390, height: 844 } });
    const nojs = await context.newPage();

    const photos = await openTote(nojs, tenant);
    // ボタンと点は JS が出すもので、JS が無ければ隠れたまま
    await expect(photos.getByRole('button', { name: '次の写真' })).toBeHidden();
    await expect(photos.locator('[data-photo-slider-nav]')).toBeHidden();

    const last = photos.locator('[data-photo-slider-slide]').last();
    expect((await last.boundingBox()).x).toBeGreaterThanOrEqual(390);
    await photos.locator('[data-photo-slider-track]').hover();
    await expect(async () => {
        await nojs.mouse.wheel(400, 0);
        expect((await last.boundingBox()).x).toBeLessThan(40);
    }).toPass();
    await context.close();

    // パソコンの幅（公式テーマは縦に並べる）: ボタンと点を出さず、写真は上から順に並ぶ
    await page.setViewportSize({ width: 1280, height: 900 });
    const wide = await openTote(page, tenant);
    await expect(wide).toHaveAttribute('data-photo-slider-wide', 'stack');
    await expect(wide).toHaveAttribute('data-photo-slider-ready', '');
    await expect(wide.locator('[data-photo-slider-nav]')).toBeHidden();
    await expect(wide.locator('[data-photo-slider-track]')).not.toHaveAttribute('tabindex', '0');
    const tops = await wide.locator('[data-photo-slider-slide]').evaluateAll((slides) => slides.map((slide) => slide.getBoundingClientRect().top));
    expect(tops.every((top, index) => index === 0 || top > tops[index - 1])).toBe(true);
});
