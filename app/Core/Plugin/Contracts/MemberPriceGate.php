<?php

declare(strict_types=1);

namespace App\Core\Plugin\Contracts;

/**
 * 見る人に値段を見せず、売らない口（ADR 0114 の店まるごと卸の店。任意）。会員の値段の口（MemberPricingHandler）を持つ App が、あわせて実装する。
 * 会員の値段の口に関数を足すと、すでに口を実装している外の App を壊すので、別の口にした（ADR 0093）。
 *
 * 値段を隠す相手には、核が次のようにする（商品は一覧・検索・商品の画面に今までどおり出す）:
 * - 札・商品の画面・種類の値段を出さず、額を 0 にして案内の文（priceNotice）に置き換える（テーマが額を直に読んでも本当の額が出ない）
 * - カートに入れさせない・注文を確定しない・カートを通さない 1 品の注文（定期便・チケット・予約・抽選）も断る
 * - 構造化データに値段を入れない。ゲストに隠す店は、商品フィードに商品を載せない
 *
 * - pricesHidden は App が入っていれば、使っていない時にも呼ばれる（$enabled が false）。
 *   使うのをやめた店で、卸の店の値段を誰にでも見せないため（グループだけの商品の hiddenListings と同じ）
 * - 誤りは核がそのまま上げる（画面の誤りにする。値段を見せてよいか分からないまま売らない）
 */
interface MemberPriceGate
{
    /** 案内の文の長さの上限（文字） */
    public const int MAX_NOTICE = 40;

    /**
     * その人に値段を見せず、売らないか。$customerAccountId はログインした会員の台帳（ゲスト・会員でない時は null）。$enabled は App を使っているか
     */
    public function pricesHidden(?string $customerAccountId, bool $enabled): bool;

    /**
     * 値段の代わりに出す案内の文（MAX_NOTICE 文字まで。空・長すぎれば核の既定の文）
     */
    public function priceNotice(): string;
}
