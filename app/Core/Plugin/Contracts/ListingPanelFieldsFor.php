<?php

declare(strict_types=1);

namespace App\Core\Plugin\Contracts;

use App\Core\Listing\Models\Listing;
use App\Core\Plugin\Manifest\SettingSpec;

/**
 * 商品の画面の App の欄（ListingPanelHandler）を、商品ごとに決める（ADR 0114。会員グループの「種類 × グループの卸価格」）。
 * 係がこれも実装したときだけ、核は fields() の代わりに fieldsFor(商品) を聞く。表示と保存の確かめは同じ答えを使う
 * （画面に出した欄と、保存で受け付ける欄がずれない）。欄の決まり（数の上限 AppManifest::MAX_SETTINGS・名前の形・型）は fields() と同じ。
 * 名前は、商品の種類の並びや数が変わっても同じ欄が同じ名前になるように作る（並びの番号で名前を作らない。保存の途中で種類が足されても、
 * 別の欄の値が別の種類に入らないように）
 */
interface ListingPanelFieldsFor
{
    /**
     * @return list<SettingSpec>
     */
    public function fieldsFor(Listing $listing): array;
}
