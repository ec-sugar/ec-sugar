{{-- ヘッダーのメニューの項目（partials.header）。店の人がメニューを入れたらその項目だけ（行き先は核が確認した店の中のパスか https で始まる URL）、
     空なら今までの項目（すべての商品・新着・メニューに載せた自由なページ）。$mark: 自由なページのリンクの印・$linkClass: リンクの class --}}
@forelse ($menu as $item)
    <a href="{{ $item['url'] }}" class="{{ $linkClass }}" data-test="menu-item">{{ $item['label'] }}</a>
@empty
    <a href="{{ route('storefront.products') }}" class="{{ $linkClass }}">すべての商品</a>
    <a href="{{ route('storefront.home') }}#new" class="{{ $linkClass }}">新着</a>
    {{-- 店の人が作った自由なページのうち、メニューに載せるもの（テーマ API 2 の $navPages。ADR 0039 区切り 3） --}}
    @foreach ($navPages as $link)
        <a href="{{ $link->url }}" class="{{ $linkClass }}" @if ($link->current) aria-current="page" @endif data-test="{{ $mark }}">{{ $link->title }}</a>
    @endforeach
@endforelse
