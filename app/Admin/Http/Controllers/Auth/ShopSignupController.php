<?php

declare(strict_types=1);

namespace App\Admin\Http\Controllers\Auth;

use App\Admin\Services\AccessRuleException;
use App\Admin\Services\ShopSignups;
use App\Admin\Services\TurnstileCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 店の申し込み（SaaS の区切り 4、ADR 0118）。画面は SPA の /signup。ログインしていない人が使う（public）。
 *
 * 1. GET  /auth/signup          受け付けているか・ショップのドメイン・ボットの確かめのサイトキー・規約の URL（どれも公開してよい値）
 * 2. POST /auth/signup/start    メールアドレス（とボットの確かめの印）。いつも同じ答え。コードはメールで届く
 * 3. POST /auth/signup/verify   メールのコードを確かめる
 * 4. POST /auth/signup/shop     店の名前とアドレスを決める。店を作る依頼を置く（作るのは queue の仕事。ADR 0117）
 * 5. POST /auth/signup/status   できあがりを聞く。できたら、最初の店のオーナーへの招待のメールが届いている（ADR 0116）
 *
 * 受け付けていないサーバーでは、1 のほかは 404
 */
final class ShopSignupController
{
    public function __construct(
        private readonly ShopSignups $signups,
        private readonly TurnstileCheck $turnstile,
    ) {}

    public function config(): JsonResponse
    {
        if (! ShopSignups::enabled()) {
            return response()->json(['enabled' => false]);
        }

        return response()->json([
            'enabled' => true,
            'shop_domain' => config('tls.shop_domain'),
            'turnstile_site_key' => TurnstileCheck::siteKey(),
            'terms_url' => ShopSignups::termsUrl(),
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $this->open();
        $data = $request->validate([
            'email' => ['required', 'string', 'email:strict', 'max:254'],
            'turnstile' => ['nullable', 'string', 'max:2048'],
        ], [], ['email' => 'メールアドレス']);

        if (! $this->turnstile->passes($data['turnstile'] ?? null, $request->ip())) {
            throw new AccessRuleException('確認できませんでした。ページを読み込み直して、もう一度お試しください');
        }

        return response()->json($this->signups->start($data['email'], $request->ip()), 202);
    }

    public function verify(Request $request): JsonResponse
    {
        $this->open();
        $data = $request->validate($this->identity() + ['code' => ['required', 'string', 'max:16']], [], ['code' => '確認コード']);
        // 画面で空白やハイフンを入れても通す
        $code = (string) preg_replace('/[\s-]/', '', mb_convert_kana($data['code'], 'n'));

        if (! $this->signups->verify($data['signup'], $data['token'], $code, $request->ip())) {
            throw new AccessRuleException('確認コードが違うか、期限が切れています。届いたメールをもう一度ご確認ください（何度も違うときは、最初からやり直してください）');
        }

        return response()->json(['step' => 'shop']);
    }

    public function shop(Request $request): JsonResponse
    {
        $this->open();
        $data = $request->validate($this->identity() + [
            'name' => ['required', 'string', 'max:100'],
            'label' => ['required', 'string', 'max:63'],
            'terms' => ['nullable', 'boolean'],
        ], [], ['name' => 'ショップの名前', 'label' => 'ショップのアドレス']);

        $created = $this->signups->createShop($data['signup'], $data['token'], $data['name'], $data['label'], (bool) ($data['terms'] ?? false), $request->ip());

        return response()->json(['step' => $created->status, 'domain' => $created->domain], 202);
    }

    public function status(Request $request): JsonResponse
    {
        $this->open();
        $data = $request->validate($this->identity());
        $status = $this->signups->status($data['signup'], $data['token']);

        abort_if($status === null, 404);

        return response()->json($status);
    }

    private function open(): void
    {
        abort_unless(ShopSignups::enabled(), 404);
    }

    /**
     * @return array<string, list<string>>
     */
    private function identity(): array
    {
        return ['signup' => ['required', 'string', 'size:26'], 'token' => ['required', 'string', 'size:64']];
    }
}
