import { expect, runFixture, test } from './support/fixtures.js';

// 店の人と店のメンバー（ADR 0116）。店のオーナー（店の人）が自分の店のメンバーを招待し、受け付け中の招待を取り消す。
// 招待のリンクから、名前とパスキーを登録してその店に入る。使えないリンクはサーバーの文を出し、トークンを URL に残さない。
// 出し分けは見た目だけで、守るのはサーバー（店の人が運営全体の API をたたいても断られる）

test('店のオーナー（店の人）がメンバーの画面で招待を送り、受け付け中に出て取り消せる', async ({ page, staff, makeTenant }) => {
    const tenant = makeTenant();
    await staff(tenant, 'owner', { shop: true });
    const email = `invited-${Date.now()}@example.com`;

    // 店の人には運営全体の項目（メンバーと権限・運営ダッシュボード）を出さない
    await page.goto(`/tenants/${tenant.id}`);
    await expect(page.getByTestId('tenant-name')).toHaveText(tenant.name);
    await page.getByRole('button', { name: /店の切り替えと運営全体/ }).click();
    await expect(page.getByTestId('nav-login-history')).toBeVisible();
    await expect(page.getByTestId('nav-members')).toHaveCount(0);
    await expect(page.getByTestId('nav-operations')).toHaveCount(0);
    await page.keyboard.press('Escape');

    // 設定の目次から「店のメンバー」へ。自分の行に「あなた」の印と店のオーナーの権限
    await page.goto(`/tenants/${tenant.id}/settings`);
    await page.getByTestId('settings-members').click();
    await expect(page).toHaveURL(new RegExp(`/tenants/${tenant.id}/settings/members$`));
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('店のメンバー');
    const me = page.getByTestId('shop-member-row').filter({ has: page.getByTestId('shop-member-me') });
    await expect(me).toHaveCount(1);
    await expect(me.getByTestId('shop-member-level')).toHaveValue('owner');
    await expect(me.getByTestId('shop-member-remove')).toHaveCount(0);
    await expect(page.getByTestId('shop-invitations-empty')).toBeVisible();

    // 招待を送る（パスキーでもう一度確認する）。画面には「送りました」とだけ出る
    await page.getByTestId('shop-invite-email').fill(email);
    await page.getByTestId('shop-invite-level').selectOption('operate');
    await page.getByTestId('shop-invite-send').click();
    const dialog = page.getByRole('dialog', { name: '本人確認' });
    await expect(dialog).toBeVisible();
    await dialog.getByTestId('confirm-passkey').click();
    await dialog.getByTestId('confirm-continue').click();
    await expect(page.getByTestId('shop-members-message')).toHaveText('招待のメールを送りました。');
    const row = page.getByTestId('shop-invitation-row').filter({ hasText: email });
    await expect(row).toHaveCount(1);
    await expect(row).toContainText('運用');
    await expect(page.getByTestId('shop-invite-email')).toHaveValue('');

    // 読み直しても受け付け中に残り、取り消すと消える
    await page.reload();
    await expect(page.getByTestId('shop-invitation-row').filter({ hasText: email })).toHaveCount(1);
    await page.getByTestId('shop-invitation-row').filter({ hasText: email }).getByTestId('shop-invitation-revoke').click();
    await page.getByTestId('confirm-shop-invitation-revoke').click();
    await expect(page.getByTestId('shop-members-message')).toHaveText(`${email} への招待を取り消しました。`);
    await expect(page.getByTestId('shop-invitation-row')).toHaveCount(0);
    await expect(page.getByTestId('shop-invitations-empty')).toBeVisible();

    // 画面で隠すのは見た目だけ。運営全体の API は、店のオーナーの店の人でもサーバーが断る
    const statuses = await page.evaluate(async () => {
        const headers = { Accept: 'application/json' };

        return {
            members: await fetch('/api/members', { headers }).then((r) => r.status),
            operations: await fetch('/api/operations', { headers }).then((r) => r.status),
        };
    });
    expect(statuses).toEqual({ members: 403, operations: 403 });
});

test('使えない招待のリンクで /invite を開くとサーバーの文が出て、トークンは URL に残らない', async ({ page }) => {
    await page.goto(`/invite#${'0'.repeat(64)}`);
    await expect(page.getByTestId('invite-invalid')).toContainText('この招待のリンクは使えません');
    expect(page.url()).not.toContain('#');
    await expect(page.getByTestId('invite-accept')).toHaveCount(0);

    // 形の合わないトークンはサーバーへ送らずに断る
    await page.goto('/invite#not-a-token');
    await expect(page.getByTestId('invite-invalid')).toBeVisible();
    expect(page.url()).not.toContain('#');
});

test('招待のリンクから名前とパスキーを登録して、その店に入れる（同じリンクは 2 度使えない）', async ({ page, authenticator, makeTenant }) => {
    void authenticator;
    const tenant = makeTenant();
    const invitation = runFixture('invitation', tenant.id, '--level=operate');

    await page.goto(invitation.url);
    // トークンは読んだらすぐ URL から消える
    await expect(page.getByTestId('invite-facts')).toContainText(tenant.name);
    expect(page.url()).toMatch(/\/invite$/);
    await expect(page.getByTestId('invite-facts')).toContainText('運用');

    // はじめての人は名前を入れて受け、そのままパスキーの登録へ（登録のトークンも URL に載らない）
    await expect(page.getByTestId('invite-accept')).toBeDisabled();
    await page.getByTestId('invite-name').fill('招待 花子');
    await page.getByTestId('invite-accept').click();
    await expect(page).toHaveURL(/\/enroll$/);
    await expect(page.getByTestId('enroll-operator')).toHaveText('招待 花子');
    await page.getByTestId('wizard-start').click();
    await page.getByTestId('wizard-next').click();
    await page.getByTestId('passkey-name').fill('仮想の認証器 A');
    await page.getByTestId('enroll').click();
    await page.getByTestId('wizard-finish').click();

    // 見られる店は招待された 1 つだけなので、ホームからその店へ入る
    await expect(page.getByTestId('tenant-name')).toHaveText(tenant.name);

    // 受けたリンクは 2 度使えない
    await page.goto(invitation.url);
    await expect(page.getByTestId('invite-invalid')).toContainText('この招待のリンクは使えません');
});
