{{--
    住所の入力欄（核の部品）。注文の入力のご依頼主・お届け先と、会員の届け先（ADR 0044 の 3）・贈り物の受け取り（ADR 0055）で同じ 1 つを使う。
    - 注文の入力: <x-storefront::address-fields :form="$form" prefix="buyer" />（$form は CheckoutForm、prefix は buyer か recipient。名前は buyer[…]）
    - 会員の届け先: <x-storefront::address-fields :form="$form" />（$form は ['values' => [...], 'errors' => [...]]。名前は address[…]。決まりは注文の入力のお届け先と同じ）
    郵便番号を入れると、核の JavaScript が住所を入れる（data-postal-* の印）。欄の並びと見出しは App\Storefront\View\AddressInputs。
    見た目は核の CSS（purchase.css の .sugar-address-fields。会員の画面の中では会員の欄の形）
--}}
@props(['form', 'prefix' => null])
<div class="sugar-address-fields" data-postal-group>
    @foreach ($prefix === null ? \App\Storefront\View\AddressInputs::member($form) : \App\Storefront\View\AddressInputs::checkout($form, $prefix) as $field)
        <x-storefront::input-field :field="$field" />
    @endforeach
    <p class="sugar-address-fields__status" data-postal-status aria-live="polite"></p>
</div>
