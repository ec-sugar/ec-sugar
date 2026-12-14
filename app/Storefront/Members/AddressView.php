<?php

declare(strict_types=1);

namespace App\Storefront\Members;

use App\Core\Party\Models\CustomerAddress;
use App\Storefront\Checkout\CheckoutInput;

/**
 * 会員の届け先を画面に出す形（ADR 0044 の 3）。出すのは会員自身が入れた届け先だけ
 */
final class AddressView
{
    // 届け先の入力欄の並びは、注文の入力と同じものを App\Storefront\View\AddressInputs が持つ（核の部品 address-fields）

    /**
     * @return array{id: string, default: bool, name: string, phone: string, postal: string, prefecture: string, city: string, line1: string, line2: string|null, summary: string}
     */
    public static function of(CustomerAddress $address): array
    {
        $a = $address->address;

        return [
            'id' => $address->id,
            'default' => $address->is_default,
            ...$a,
            'summary' => '〒'.CheckoutInput::postalLabel($a['postal']).' '.$a['prefecture'].$a['city'].$a['line1'].($a['line2'] === null ? '' : ' '.$a['line2']),
        ];
    }

    /**
     * 住所の項目だけ（同じ届け先かを比べるため）
     *
     * @param  array<string, mixed>  $address
     * @return array<string, mixed>
     */
    public static function fields(array $address): array
    {
        return array_intersect_key($address, array_flip(CheckoutInput::ADDRESS_FIELDS));
    }
}
