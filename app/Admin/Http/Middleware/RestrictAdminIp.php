<?php

declare(strict_types=1);

namespace App\Admin\Http\Middleware;

use App\Admin\Services\AdminEntrance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 管理画面の接続元を制限する（CONCEPT 7.2）。拒否は 404（管理画面の存在を教えない）。
 *
 * 本番で ADMIN_ALLOWED_IPS が空なら全部拒否する（設定漏れで全世界に開かないように、閉じる側に倒す）。
 * 本当にどこからでも受けるなら、0.0.0.0/0,::/0 と明示する。
 *
 * 入口を開いた形（ADMIN_ENTRANCE=open。ADR 0119）では、ここでは断らない: ホストは誰でも開け、
 * 接続元の制限は運営のアカウントにだけ掛ける（ログインの完了・ログインした後の毎回・パスキーの登録・回復・運営あての招待。判定は AdminEntrance）
 */
final class RestrictAdminIp
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(AdminEntrance::open() || AdminEntrance::sourceAllowed($request->ip()), 404);

        return $next($request);
    }
}
