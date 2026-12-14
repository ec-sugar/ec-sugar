<?php

declare(strict_types=1);

namespace App\Admin\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * ボットの確かめ（Cloudflare Turnstile。ADR 0118）。申し込みを始める時だけ。鍵（ADMIN_SIGNUP_TURNSTILE_SITE_KEY・_SECRET）が
 * 両方ある時だけ働き、無ければ確かめない（回数の上限だけで守る。Cloudflare を使わない設置・開発・テスト）。
 *
 * - 送るのは、ブラウザが受け取った印・秘密の鍵・接続元だけ（メールアドレスは送らない）
 * - Cloudflare につながらない・答えがおかしい時は通さない（確かめを黙って外さない）。5 秒で諦める
 * - 外への通信なので、本番の出口の許す一覧（docker/egress/allow.txt）に challenges.cloudflare.com がある
 */
final class TurnstileCheck
{
    private const string ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /**
     * 画面に渡すサイトキー（確かめが働いている時だけ）
     */
    public static function siteKey(): ?string
    {
        $site = config('admin.signup.turnstile.site_key');
        $secret = config('admin.signup.turnstile.secret');

        return is_string($site) && preg_match('/\A[0-9A-Za-z_-]{10,100}\z/', $site) === 1 && is_string($secret) && $secret !== '' ? $site : null;
    }

    /**
     * 鍵が片方だけ・形が違う（入れたつもりで働いていない）。この時は確かめを黙って外さず、通さない
     */
    public static function misconfigured(): bool
    {
        $set = static fn (mixed $v): bool => is_string($v) && $v !== '';

        return self::siteKey() === null && ($set(config('admin.signup.turnstile.site_key')) || $set(config('admin.signup.turnstile.secret')));
    }

    public function passes(?string $response, ?string $ip): bool
    {
        if (self::misconfigured()) {
            Log::error('ボットの確かめの鍵が片方だけか、形が違います（申し込みを通しません）。ADMIN_SIGNUP_TURNSTILE_SITE_KEY と ADMIN_SIGNUP_TURNSTILE_SECRET を確かめてください');

            return false;
        }

        if (self::siteKey() === null) {
            return true;
        }

        if ($response === null || $response === '' || strlen($response) > 2048) {
            return false;
        }

        try {
            $answer = Http::asForm()->timeout(5)->connectTimeout(3)->acceptJson()->post(self::ENDPOINT, array_filter([
                'secret' => (string) config('admin.signup.turnstile.secret'),
                'response' => $response,
                'remoteip' => $ip,
            ], static fn (?string $v): bool => $v !== null));
        } catch (ConnectionException $e) {
            Log::warning('ボットの確かめに失敗（つながらない）', ['error' => $e->getMessage()]);

            return false;
        }

        return $answer->successful() && $answer->json('success') === true;
    }
}
