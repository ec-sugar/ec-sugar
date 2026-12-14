<?php

declare(strict_types=1);

namespace App\Admin\Http\Controllers\Api;

use App\Admin\Services\LinkTargets;
use App\Core\Section\FieldType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * セクションのリンクの欄の行き先の候補（EnterTenant の後）。読むだけで何も書かない。
 *
 * - q: 商品の名前で探す言葉（LinkTargets::QUERY_MAX 文字まで。無ければ商品は返さない）
 * - path: 欄に入っている値。商品のパス（/products/{ID}）なら、その商品の名前も返す（欄の下に名前を出すため）
 */
final class LinkTargetController
{
    public function index(Request $request, LinkTargets $targets): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:'.LinkTargets::QUERY_MAX],
            'path' => ['nullable', 'string', 'max:'.FieldType::LINK_MAX],
        ]);

        $query = isset($data['q']) ? trim((string) $data['q']) : null;

        return response()->json($targets->all($query === '' ? null : $query, isset($data['path']) ? (string) $data['path'] : null));
    }
}
