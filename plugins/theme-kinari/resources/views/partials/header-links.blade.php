{{-- ヘッダーのメニューの項目（partials.header）。店の人がメニューを入れたらその項目だけ（行き先は核が確認した店の中のパスか https で始まる URL）、
     空なら今までの項目。$panel: 開け閉めのメニューの中（ご注文の確認も載せる）か、広い画面の案内の並びか。$mark: 自由なページのリンクの印 --}}
@forelse ($menu as $item)
    <a href="{{ $item['url'] }}" class="inline-flex min-h-11 items-center" data-test="menu-item">{{ $item['label'] }}</a>
@empty
    <a href="{{ route('storefront.products') }}" class="inline-flex min-h-11 items-center">すべての商品</a>
    <a href="{{ route('storefront.home') }}#category" class="inline-flex min-h-11 items-center">カテゴリ</a>
    <a href="{{ route('storefront.home') }}#looks" class="inline-flex min-h-11 items-center">コーディネート</a>
    {{-- 店の人が作った自由なページのうち、メニューに載せるもの（テーマ API 2 の $navPages。ADR 0039 区切り 3） --}}
    @foreach ($navPages as $link)
        <a href="{{ $link->url }}" class="inline-flex min-h-11 items-center" @if ($link->current) aria-current="page" @endif data-test="{{ $mark }}">{{ $link->title }}</a>
    @endforeach
    @if ($panel)
        <a href="{{ route('storefront.orders.lookup') }}" class="inline-flex min-h-11 items-center">ご注文の確認</a>
    @endif
    <a href="#about" class="inline-flex min-h-11 items-center">お店について</a>
@endforelse
