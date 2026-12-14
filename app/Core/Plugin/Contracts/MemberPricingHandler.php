<?php

declare(strict_types=1);

namespace App\Core\Plugin\Contracts;

use App\Core\Plugin\MemberGroup;

/**
 * 会員の値段の口（ADR 0114。App「会員グループ」が実装する）。店で 1 つの App だけ。
 * 核は「その会員に出す種類の単価を差し替える」「見せない商品を除く」だけを持ち、誰がどのグループで、種類ごとにいくらかは App が決める。
 * 差し替えた単価の明細には、クーポン・自動の割引・会員価格を重ねない（核が値引きの対象から外す）。
 *
 * - groupOf・variantPrices は、この店で App を使っている時だけ呼ばれる（店の文脈の中）。渡す台帳は、ログインした会員の台帳（注文の確定では錠の中で）
 * - hiddenListings は App が入っていれば、使っていない時にも呼ばれる（$enabled が false）。使うのをやめた時に、グループだけの商品を誰にでも見せないため
 */
interface MemberPricingHandler
{
    /** 1 回に聞く種類の数の上限（カートの行とページの種類の分。核はこれより多く渡さない） */
    public const int MAX_VARIANTS = 500;

    /**
     * その会員が入っているグループ（印と名前）。無ければ null
     */
    public function groupOf(string $customerAccountId): ?MemberGroup;

    /**
     * その会員に出す種類ごとの単価（税込みの円。商品の税率のまま）。差し替えの無い種類は返さない
     *
     * @param  list<string>  $variantIds  MAX_VARIANTS 件まで
     * @return array<string, int> 種類の ID => 単価
     */
    public function variantPrices(string $customerAccountId, array $variantIds): array;

    /**
     * 見る人に見せない商品の ID（グループだけの商品など）。$customerAccountId はログインした会員の台帳（ゲスト・会員でない時は null）。$enabled は App を使っているか
     *
     * @return list<string>
     */
    public function hiddenListings(?string $customerAccountId, bool $enabled): array;
}
