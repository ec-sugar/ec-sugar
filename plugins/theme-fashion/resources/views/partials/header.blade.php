{{-- ヘッダー（セクション header。外枠が $sections から読む）。$pattern: default 今までの形（左に案内、中央に店の名前、右に道具。狭い画面では案内が 2 行目）・
     centered 店の名前を大きく中央（左に開け閉めのメニュー、右に道具）・compact 細い 1 行（店の名前・案内・道具。狭い画面では案内を開け閉めのメニューに）。
     $showSearch・$showAccount は店の人が「出さない」を選んだときだけ false。カートはどの形でも出す（数の印は核の cart.js が書き換える）。
     $menu は店の人が入れたメニュー（文字と行き先のそろったものだけ。空なら今までの項目。partials.header-links）。
     メニューは <details> なので JS が無くても開け閉めでき、閉じる動きと Esc は核が付ける（resources/storefront/motion.js） --}}
@if ($pattern === 'centered')
    <header class="relative grid min-h-20 grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-2 px-3 py-3 sm:min-h-28 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] sm:gap-6 sm:px-[2.5%]" data-test="header" data-pattern="centered">
        <details class="justify-self-start" data-motion-menu data-test="menu">
            <summary class="fashion-icon-link cursor-pointer list-none [&::-webkit-details-marker]:hidden" aria-label="メニュー">@include('theme-fashion::partials.icon', ['name' => 'menu', 'size' => 22])</summary>
            <nav aria-label="メニュー" class="absolute inset-x-0 top-full z-40 flex flex-col border-b border-line bg-canvas px-3 py-3 text-xs sm:px-[2.5%]" data-motion-menu-panel>
                @include('theme-fashion::partials.header-links', ['mark' => 'menu-nav-page', 'linkClass' => 'inline-flex min-h-11 items-center'])
            </nav>
        </details>
        <a href="{{ route('storefront.home') }}" class="fashion-logo max-w-none text-[22px] sm:text-[34px]" data-test="shop-logo">{{ $shop->name }}</a>
        @include('theme-fashion::partials.header-tools', ['wrap' => 'flex items-center justify-end sm:gap-2'])
    </header>
@elseif ($pattern === 'compact')
    <header class="relative flex min-h-14 items-center gap-3 border-b border-line px-3 py-1 sm:px-[2.5%] lg:gap-8" data-test="header" data-pattern="compact">
        <details class="lg:hidden" data-motion-menu data-test="menu">
            <summary class="fashion-icon-link cursor-pointer list-none [&::-webkit-details-marker]:hidden" aria-label="メニュー">@include('theme-fashion::partials.icon', ['name' => 'menu'])</summary>
            <nav aria-label="メニュー" class="absolute inset-x-0 top-full z-40 flex flex-col border-b border-line bg-canvas px-3 py-3 text-xs sm:px-[2.5%]" data-motion-menu-panel>
                @include('theme-fashion::partials.header-links', ['mark' => 'menu-nav-page', 'linkClass' => 'inline-flex min-h-11 items-center'])
            </nav>
        </details>
        <a href="{{ route('storefront.home') }}" class="fashion-logo min-w-0 max-w-none text-left text-lg" data-test="shop-logo">{{ $shop->name }}</a>
        {{-- 広い画面だけ 1 行に並べる（項目が多ければ折り返す。隠して減らさない） --}}
        <nav aria-label="店内の案内" class="fashion-nav hidden min-w-0 flex-1 lg:flex">
            @include('theme-fashion::partials.header-links', ['mark' => 'nav-page', 'linkClass' => ''])
        </nav>
        @include('theme-fashion::partials.header-tools', ['wrap' => 'ml-auto flex shrink-0 items-center'])
    </header>
@else
    <header class="fashion-header" data-test="header" data-pattern="default">
        {{-- 狭い画面ではこの並びが 2 段目に折り返す --}}
        <nav aria-label="店内の案内" class="fashion-nav">
            @include('theme-fashion::partials.header-links', ['mark' => 'nav-page', 'linkClass' => ''])
        </nav>
        <a href="{{ route('storefront.home') }}" class="fashion-logo" data-test="shop-logo">{{ $shop->name }}</a>
        @include('theme-fashion::partials.header-tools', ['wrap' => 'fashion-tools'])
    </header>
@endif
