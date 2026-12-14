<?php

declare(strict_types=1);

namespace App\Admin\Http\Controllers\Api;

use App\Admin\Models\Operator;
use App\Admin\Models\ShopRequest;
use App\Admin\Services\AccessRuleException;
use App\Admin\Services\ShopProvisioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 管理画面から店を作る依頼（ADR 0117）。運営のオーナーだけ（RequireOwner）、置くのは直前の再確認の後。
 * 置くだけで、店とその DB は queue の仕事が作る。複数の店の形（ADR 0090）でだけ: ホストは「1 段目.ショップのドメイン」
 */
final class ShopRequestController
{
    public function __construct(private readonly ShopProvisioning $provisioning) {}

    public function index(): JsonResponse
    {
        return response()->json($this->present());
    }

    public function store(Request $request): JsonResponse
    {
        $parent = config('tls.shop_domain');
        // 決まりに反するほかの断りと同じ形（見せてよい文。AccessRuleException）で返す
        if (config('tls.shops') !== 'multi' || ! is_string($parent) || $parent === '') {
            throw new AccessRuleException('店を足せるのは複数の店の形だけです（サーバーで sudo ec-sugar shops multi）。');
        }

        $data = $request->validate([
            'id' => ['required', 'string', 'max:32'],
            'label' => ['required', 'string', 'max:63'],
            'name' => ['required', 'string', 'max:100'],
            'owner_email' => ['required', 'string', 'email:strict', 'max:254'],
        ], [], ['id' => '店の ID', 'label' => 'ショップのアドレス', 'name' => '店の名前', 'owner_email' => '店のオーナーのメールアドレス']);

        $operator = $request->user('operator');
        assert($operator instanceof Operator);
        $this->provisioning->request($data['id'], $data['name'], $data['label'].'.'.$parent, $data['owner_email'], $operator, $request->ip());

        return response()->json($this->present(), 202);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(): array
    {
        return [
            'shop_domain' => config('tls.shops') === 'multi' ? config('tls.shop_domain') : null,
            'requests' => ShopRequest::query()->orderByDesc('created_at')->limit(50)->get()->map(static fn (ShopRequest $r): array => [
                'id' => $r->id,
                'tenant_id' => $r->tenant_id,
                'domain' => $r->domain,
                'name' => $r->name,
                'owner_email' => $r->owner_email,
                'status' => $r->status,
                'failure' => $r->failure,
                'created_at' => $r->created_at->utc()->format('Y-m-d\TH:i:s\Z'),
            ])->values(),
        ];
    }
}
