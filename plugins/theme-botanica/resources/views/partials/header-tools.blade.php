{{-- ヘッダーの右の道具（partials.header）。検索の入口（商品の一覧の検索の欄へ）・会員の入口・カート。絵柄だけなので文字は読み上げに。
     $wrap: 並べる箱の class（今までの形は .botanica-tools。狭い画面でグリッドの 2 列目に置く） --}}
<div class="{{ $wrap }}">
    @if ($showSearch)
        <a href="{{ route('storefront.products') }}" aria-label="商品を検索" class="botanica-icon-link" data-test="header-search">@include('theme-botanica::partials.icon', ['name' => 'search'])</a>
    @endif
    @if ($showAccount)
        {{-- 会員の入口（テーマ API 2 の $account。ログイン中はマイページ、ほかはログイン）。ご注文の確認は案内に --}}
        <a href="{{ $account->url }}" aria-label="{{ $account->label }}" class="botanica-icon-link" @if ($account->current) aria-current="page" @endif data-test="account-link">@include('theme-botanica::partials.icon', ['name' => 'account'])</a>
    @endif
    {{-- カートはどの形でも出す --}}
    <a href="{{ route('storefront.cart') }}" class="botanica-icon-link relative" aria-label="カート（{{ $cartCount }} 点）" data-test="cart-link" data-cart-link>
        @include('theme-botanica::partials.icon', ['name' => 'bag'])
        <span class="absolute top-0 right-0 min-w-4 rounded-full bg-accent px-1 text-center text-[10px] text-on-accent {{ $cartCount > 0 ? '' : 'hidden' }}" aria-hidden="true" data-test="cart-count" data-cart-count>{{ $cartCount }}</span>
    </a>
</div>
