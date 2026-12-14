<?php

declare(strict_types=1);

namespace App\Admin\Services;

use App\Admin\Models\Operator;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * 管理画面の入口の形と、接続元の制限の判定（ADR 0119）。判定はここ 1 か所に集める。
 *
 * - restricted（既定）: 管理画面のホストごと、決めた接続元（ADMIN_ALLOWED_IPS）からしか開けない（今までの形。CONCEPT 7.2）
 * - open: ホストは誰でも開ける（店の人のログイン・招待・ショップの申し込みのため）。**運営のアカウント**だけ、決めた接続元からしか使えない
 *   （ログインの完了・ログインした後の毎回・パスキーの登録・回復・運営あての招待）
 *
 * どちらの形でも、本番で接続元の一覧が空なら運営は誰も入れない（設定漏れで開かない。閉じる側に倒す）
 */
final class AdminEntrance
{
    public const string RESTRICTED = 'restricted';

    public const string OPEN = 'open';

    /**
     * ホストを誰でも開ける形か（決まった値のほかは、閉じる側に倒す）
     */
    public static function open(): bool
    {
        return config('admin.entrance') === self::OPEN;
    }

    /**
     * 決めた接続元の中か。一覧が空なら、本番は全部断る（開発は通す）
     */
    public static function sourceAllowed(?string $ip): bool
    {
        /** @var list<string> $allowed */
        $allowed = config('admin.allowed_ips');

        if ($allowed === []) {
            return ! app()->isProduction();
        }

        return $ip !== null && IpUtils::checkIp($ip, $allowed);
    }

    /**
     * このアカウントが、この接続元から管理画面を使ってよいか。
     * 店の人（kind = shop）は、開いた形ならどこからでも。運営のアカウントは、いつも決めた接続元からだけ
     */
    public static function allows(Operator $operator, ?string $ip): bool
    {
        return (self::open() && $operator->isShopPerson()) || self::sourceAllowed($ip);
    }
}
