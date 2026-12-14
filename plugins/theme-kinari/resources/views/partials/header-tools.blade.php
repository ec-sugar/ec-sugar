{{-- ヘッダーの右の道具（partials.header）。検索の入口（商品の一覧の検索の欄へ）・会員の入口・カート。絵柄だけなので文字は読み上げに。
     $searchOnPhone: 狭い画面でも検索の入口を出すか（今までの形は出さない。メニューの「すべての商品」から探せる）。
     前の見た目だけの検索とお気に入りの絵柄は置かない（押しても何も起きなかったため。お気に入りは App を使う店だけの画面） --}}
<div class="flex items-center justify-end gap-1">
    @if ($showSearch)
        <a href="{{ route('storefront.products') }}" @class(['size-11 items-center justify-center', 'flex' => $searchOnPhone, 'hidden sm:flex' => ! $searchOnPhone]) aria-label="商品を探す" data-test="header-search">@include('theme-kinari::partials.icon', ['name' => 'search'])</a>
    @endif
    @if ($showAccount)
        {{-- 会員の入口（テーマ API 2 の $account。ログイン中はマイページ、ほかはログイン） --}}
        <a href="{{ $account->url }}" class="flex size-11 items-center justify-center" aria-label="{{ $account->label }}" @if ($account->current) aria-current="page" @endif data-test="account-link">@include('theme-kinari::partials.icon', ['name' => 'account'])</a>
    @endif
    {{-- カートはどの形でも出す --}}
    <a href="{{ route('storefront.cart') }}" class="relative flex size-11 items-center justify-center" aria-label="カート（{{ $cartCount }} 点）" data-test="cart-link" data-cart-link>
        @include('theme-kinari::partials.icon', ['name' => 'bag'])
        <span class="absolute top-1.5 right-1 flex min-w-4 items-center justify-center rounded-full bg-accent px-1 text-[10px] leading-4 text-on-accent {{ $cartCount > 0 ? '' : 'hidden' }}" aria-hidden="true" data-test="cart-count" data-cart-count>{{ $cartCount }}</span>
    </a>
</div>
