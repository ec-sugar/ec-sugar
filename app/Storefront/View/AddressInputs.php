<?php

declare(strict_types=1);

namespace App\Storefront\View;

use App\Storefront\Checkout\CheckoutForm;
use App\Storefront\Postal\Prefectures;

/**
 * 住所の入力欄の並び（核の部品 <x-storefront::address-fields> が描く）。注文の入力のご依頼主・お届け先と、
 * 会員の届け先・贈り物の受け取り（ADR 0044 の 3・ADR 0055）で同じ項目・同じ見出し・同じ印を使う。
 * 決まり（長さ・形）はサーバーが確かめる（CheckoutInput::addressRules）。ここは見せ方だけで、maxlength は決まりと同じ数にそろえる
 */
final class AddressInputs
{
    /**
     * 項目 => [見出し, 種類, autocomplete, 最大の長さ, 任意か, 添え書き, 郵便番号の印, inputmode]
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: int|null, 4: bool, 5: string|null, 6: string|null, 7: string|null}>
     */
    private const array FIELDS = [
        'name' => ['お名前', 'text', 'name', 60, false, null, null, null],
        'phone' => ['電話番号', 'tel', 'tel', 13, false, 'ハイフンは無くてもかまいません', null, 'tel'],
        'postal' => ['郵便番号', 'text', 'postal-code', 8, false, '7 桁を入力すると、住所が自動で入ります', 'code', 'numeric'],
        'prefecture' => ['都道府県', 'select', 'address-level1', null, false, null, 'prefecture', null],
        'city' => ['市区町村', 'text', 'address-level2', 50, false, null, 'city', null],
        'line1' => ['町名・番地', 'text', 'address-line1', 100, false, null, 'line1', null],
        'line2' => ['建物名・部屋番号', 'text', 'address-line2', 100, true, null, null, null],
    ];

    /**
     * 注文の入力の住所（$prefix は buyer か recipient）。お届け先は autocomplete を shipping の組にする
     *
     * @return list<InputField>
     */
    public static function checkout(CheckoutForm $form, string $prefix): array
    {
        $fields = [];

        foreach (self::FIELDS as $key => $spec) {
            $path = "{$prefix}.{$key}";
            $fields[] = self::field($spec, $form->id($path), $form->name($path), $form->value($path), $form->error($path), $prefix === 'buyer' ? '' : 'shipping ', null, $key === 'line2');
        }

        return $fields;
    }

    /**
     * 注文の入力のメールアドレス（ご依頼主だけ）
     */
    public static function email(CheckoutForm $form): InputField
    {
        return new InputField($form->id('buyer.email'), $form->name('buyer.email'), $form->value('buyer.email'), $form->error('buyer.email'), 'メールアドレス',
            type: 'email', autocomplete: 'email', maxlength: 254, hint: 'ご注文確認メールをお送りします', required: true);
    }

    /**
     * 会員の届け先と贈り物の受け取りの住所（名前は address[…]）。$form は ['values' => [...], 'errors' => [...]]
     *
     * @param  array{values?: array<string, mixed>, errors?: array<string, mixed>}  $form
     * @return list<InputField>
     */
    public static function member(array $form): array
    {
        $fields = [];

        foreach (self::FIELDS as $key => $spec) {
            $value = $form['values'][$key] ?? '';
            $error = $form['errors'][$key] ?? null;
            $fields[] = self::field($spec, "address-{$key}", "address[{$key}]", is_scalar($value) ? (string) $value : '', is_string($error) ? $error : null, '', "address-error-{$key}", $key === 'line2');
        }

        return $fields;
    }

    /**
     * @param  array{0: string, 1: string, 2: string, 3: int|null, 4: bool, 5: string|null, 6: string|null, 7: string|null}  $spec
     */
    private static function field(array $spec, string $id, string $name, string $value, ?string $error, string $section, ?string $errorTest, bool $wide): InputField
    {
        [$label, $type, $autocomplete, $max, $optional, $hint, $postal, $inputmode] = $spec;

        return new InputField($id, $name, $value, $error, $label, $type, $section.$autocomplete, $inputmode, $max, $hint, $optional, ! $optional, $postal,
            $type === 'select' ? Prefectures::ALL : [], $errorTest, $wide);
    }
}
