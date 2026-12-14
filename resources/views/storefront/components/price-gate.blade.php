{{--
    値段を隠す相手への案内（店まるごと卸の店。ADR 0114、App「会員グループ」）。核の部品で、テーマの商品の画面が「カートに入れる」の代わりに置く。
    値段を隠していない時（ふつうの店・グループの会員）は何も出さない。ゲストにはログイン、ログインした会員にはマイページ（お申し込みの入口がある）へのリンク
--}}
@props(['product'])
@if ($product->card->priceHidden)
    <div {{ $attributes->merge(['class' => 'sugar-price-gate', 'data-test' => 'price-gate']) }}>
        <p class="sugar-price-gate__notice">{{ $product->card->priceNotice }}</p>
        @if (\App\Storefront\Members\Member::viewerId() === null)
            <p class="sugar-price-gate__hint">お取引のある会員さまは、ログインすると価格の表示とご注文ができます。</p>
            <a class="sugar-price-gate__link" href="{{ route('storefront.account.login') }}" data-test="price-gate-login">ログイン</a>
        @else
            <p class="sugar-price-gate__hint">価格の表示とご注文は、お取引のある会員さまだけです。お取引のお申し込みはマイページからどうぞ。</p>
            <a class="sugar-price-gate__link" href="{{ route('storefront.account') }}" data-test="price-gate-account">マイページ</a>
        @endif
    </div>
@endif
