{{-- ヘッダー（セクション header。外枠が $sections から読む）。$pattern: default 今までの形（左に一言、中央に店の名前、右に道具、下に案内）・
     centered 店の名前と一言を中央（左に開け閉めのメニュー、右に道具）・compact 細い 1 行（店の名前・案内・道具。一言は出さない。狭い画面では案内を開け閉めのメニューに）。
     $showSearch・$showAccount は店の人が「出さない」を選んだときだけ false。カートはどの形でも出す（数の印は核の cart.js が書き換える）。
     $tagline は一言（空なら出さない）。$menu は店の人が入れたメニュー（文字と行き先のそろったものだけ。空なら今までの項目。partials.header-links）。
     メニューは <details> なので JS が無くても開け閉めでき、閉じる動きと Esc は核が付ける（resources/storefront/motion.js） --}}
@if ($pattern === 'centered')
    <header class="relative grid min-h-22 grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-2 border-b border-line px-4 py-3 sm:min-h-30 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] sm:gap-6 sm:px-[2.5%]" data-test="header" data-pattern="centered">
        <details class="justify-self-start" data-motion-menu data-test="menu">
            <summary class="botanica-icon-link cursor-pointer list-none [&::-webkit-details-marker]:hidden" aria-label="メニュー">@include('theme-botanica::partials.icon', ['name' => 'menu', 'size' => 22])</summary>
            <nav aria-label="メニュー" class="absolute inset-x-0 top-full z-40 flex flex-col border-b border-line bg-canvas px-4 py-3 font-mincho text-sm sm:px-[2.5%]" data-motion-menu-panel>
                @include('theme-botanica::partials.header-links', ['mark' => 'menu-nav-page', 'linkClass' => 'inline-flex min-h-11 items-center'])
            </nav>
        </details>
        <div class="flex min-w-0 flex-col items-center gap-1 text-center">
            <a href="{{ route('storefront.home') }}" class="botanica-logo max-w-none text-[24px] sm:text-[36px]" data-test="shop-logo">{{ $shop->name }}</a>
            @if ($tagline)
                <p class="font-display text-sm text-accent [overflow-wrap:anywhere] sm:text-lg" data-test="header-tagline">{{ $tagline }}</p>
            @endif
        </div>
        @include('theme-botanica::partials.header-tools', ['wrap' => 'flex items-center justify-end sm:gap-2'])
    </header>
@elseif ($pattern === 'compact')
    <header class="relative flex min-h-14 items-center gap-3 border-b border-line px-4 py-1 sm:px-[2.5%] lg:gap-8" data-test="header" data-pattern="compact">
        <details class="lg:hidden" data-motion-menu data-test="menu">
            <summary class="botanica-icon-link cursor-pointer list-none [&::-webkit-details-marker]:hidden" aria-label="メニュー">@include('theme-botanica::partials.icon', ['name' => 'menu'])</summary>
            <nav aria-label="メニュー" class="absolute inset-x-0 top-full z-40 flex flex-col border-b border-line bg-canvas px-4 py-3 font-mincho text-sm sm:px-[2.5%]" data-motion-menu-panel>
                @include('theme-botanica::partials.header-links', ['mark' => 'menu-nav-page', 'linkClass' => 'inline-flex min-h-11 items-center'])
            </nav>
        </details>
        <a href="{{ route('storefront.home') }}" class="botanica-logo min-w-0 max-w-none text-left text-xl" data-test="shop-logo">{{ $shop->name }}</a>
        {{-- 広い画面だけ 1 行に並べる（項目が多ければ折り返す。隠して減らさない） --}}
        <nav aria-label="店内の案内" class="hidden min-w-0 flex-1 flex-wrap items-center gap-x-8 font-mincho text-[13px] lg:flex">
            @include('theme-botanica::partials.header-links', ['mark' => 'nav-page', 'linkClass' => 'inline-flex min-h-11 items-center'])
        </nav>
        @include('theme-botanica::partials.header-tools', ['wrap' => 'ml-auto flex shrink-0 items-center'])
    </header>
@else
    <header class="botanica-header" data-test="header" data-pattern="default">
        {{-- 一言が空でも左の列は残す（店の名前を中央に保つ） --}}
        <p class="botanica-header-caption" @if ($tagline) data-test="header-tagline" @endif>{{ $tagline }}</p>
        <a href="{{ route('storefront.home') }}" class="botanica-logo" data-test="shop-logo">{{ $shop->name }}</a>
        @include('theme-botanica::partials.header-tools', ['wrap' => 'botanica-tools'])
    </header>
    {{-- 狭い画面でも同じ並びが折り返す --}}
    <nav aria-label="店内の案内" class="botanica-nav">
        @include('theme-botanica::partials.header-links', ['mark' => 'nav-page', 'linkClass' => ''])
    </nav>
@endif
