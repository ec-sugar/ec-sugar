<?php

declare(strict_types=1);

namespace App\Admin\Http\Middleware;

use App\Admin\Models\Operator;
use App\Admin\Services\AuditLog;
use App\Admin\Services\OperatorAccess;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * その店の店のオーナーだけの経路（ADR 0116）: 店の名前・サンプルの片付け・App のデータを消す・店のメンバー。
 * 運営のオーナーはどの店でも店のオーナー。EnterTenant の内側（店の文脈の中）に置く。断ったら監査ログに残す
 */
final class RequireShopOwner
{
    public function __construct(
        private readonly OperatorAccess $access,
        private readonly AuditLog $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $operator = $request->user('operator');

        if (! $operator instanceof Operator || ! tenancy()->initialized || ! is_string($request->attributes->get(EnterTenant::LEVEL))) {
            throw new LogicException('RequireShopOwner は EnterTenant の内側の経路に置く');
        }

        $tenantId = (string) tenant()?->getTenantKey();

        if (! $this->access->ownsShop($operator, $tenantId)) {
            $this->audit->record('operator.tenant_denied', $operator, [
                'reason' => 'not_shop_owner',
                'method' => $request->method(),
                'route' => $request->route()?->uri(),
            ], tenantId: $tenantId, ip: $request->ip());

            abort(403, '店のオーナーだけの操作です。');
        }

        return $next($request);
    }
}
