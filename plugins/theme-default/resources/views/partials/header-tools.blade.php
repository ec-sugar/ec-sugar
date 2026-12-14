{{-- ヘッダーの右の道具（partials.header）。検索の入口（$searchLink。検索の欄を別に置く形では false）・会員の入口・カート。
     $label: 広い画面で「ログイン」「カート」の文字も出すか（狭い画面では絵柄だけにし、文字は読み上げに残す） --}}
<div class="flex items-center justify-end gap-1">
    @if ($showSearch && ($searchLink ?? true))
        {{-- 商品の一覧（検索の欄がある画面）へ --}}
        <a href="{{ route('storefront.products') }}" class="inline-flex size-11 items-center justify-center rounded-full text-ink hover:text-ink" aria-label="商品を探す" data-test="header-search">@include('theme-default::partials.icon', ['name' => 'search'])</a>
    @endif
    @if ($showAccount)
        {{-- 会員の入口（テーマ API 2 の $account。ログイン中はマイページ、ほかはログイン） --}}
        <a href="{{ $account->url }}" @class(['inline-flex h-11 min-w-11 items-center justify-center gap-2 rounded-full px-2.5 text-[13px] text-ink hover:text-ink', 'sm:px-3.5' => $label]) @if ($account->current) aria-current="page" @endif data-test="account-link">
            @include('theme-default::partials.icon', ['name' => 'account'])
            <span @class(['sr-only', 'sm:not-sr-only' => $label])>{{ $account->label }}</span>
        </a>
    @endif
    {{-- カートはどの形でも出す --}}
    <a href="{{ route('storefront.cart') }}" @class(['inline-flex h-11 items-center gap-2 rounded-full bg-photo px-3.5 text-[13px] text-ink hover:text-ink', 'sm:px-4.5' => $label]) aria-label="カート（{{ $cartCount }} 点）" data-test="cart-link" data-cart-link>
        @include('theme-default::partials.icon', ['name' => 'bag'])
        @if ($label)
            <span class="hidden sm:inline">カート</span>
        @endif
        <span class="tabular flex h-5 min-w-5 items-center justify-center rounded-full bg-ink px-1.5 text-[11px] text-on-accent {{ $cartCount > 0 ? '' : 'hidden' }}" aria-hidden="true" data-test="cart-count" data-cart-count>{{ $cartCount }}</span>
    </a>
</div>
