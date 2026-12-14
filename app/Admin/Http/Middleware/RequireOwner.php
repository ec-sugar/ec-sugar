<?php

declare(strict_types=1);

namespace App\Admin\Http\Middleware;

use App\Admin\Models\Operator;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 運営のオーナーだけの経路（メンバーと権限・運営全体の画面。ADR 0024）。auth:operator の後に置く。
 * 店の人（ADR 0116）はどの店の店のオーナーでも届かない。店の中の店のオーナーの操作は RequireShopOwner
 */
final class RequireOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        $operator = $request->user('operator');

        abort_unless($operator instanceof Operator && $operator->isOperatorOwner(), 403, 'オーナーだけの操作です。');

        return $next($request);
    }
}
