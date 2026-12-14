{{-- ヘッダー（セクション header。外枠が $sections から読む）。$pattern: default 今までの形（左にメニューと案内、中央に店の名前、右に道具）・
     centered 店の名前を大きく中央（左に開け閉めのメニューだけ、右に道具）・compact 細い 1 行（店の名前・案内・道具。狭い画面では案内を開け閉めのメニューに）。
     $showSearch・$showAccount は店の人が「出さない」を選んだときだけ false。カートはどの形でも出す（数の印は核の cart.js が書き換える）。
     $menu は店の人が入れたメニュー（文字と行き先のそろったものだけ。空なら今までの項目。partials.header-links）。
     メニューは <details> なので JS が無くても開け閉めでき、閉じる動きと Esc は核が付ける（resources/storefront/motion.js） --}}
@if ($pattern === 'compact')
    <header class="relative border-b border-line" data-test="header" data-pattern="compact">
        <div class="mx-auto flex min-h-14 max-w-[1360px] items-center gap-3 px-5 py-1 sm:px-8 lg:gap-8">
            <details class="-ml-1 lg:hidden" data-motion-menu data-test="menu">
                <summary class="flex size-11 cursor-pointer list-none items-center justify-center [&::-webkit-details-marker]:hidden" aria-label="メニュー">@include('theme-kinari::partials.icon', ['name' => 'menu', 'size' => 20])</summary>
                <nav aria-label="メニュー" class="absolute inset-x-0 top-full z-40 flex flex-col border-b border-line bg-canvas px-5 py-3 text-sm sm:px-8" data-motion-menu-panel>
                    @include('theme-kinari::partials.header-links', ['panel' => true, 'mark' => 'menu-nav-page'])
                </nav>
            </details>
            <a href="{{ route('storefront.home') }}" class="font-display min-w-0 text-lg leading-tight tracking-[0.16em] [overflow-wrap:anywhere]" data-test="shop-logo">{{ $shop->name }}</a>
            {{-- 広い画面だけ 1 行に並べる（項目が多ければ折り返す。隠して減らさない） --}}
            <nav aria-label="店内の案内" class="hidden min-w-0 flex-1 flex-wrap items-center gap-x-7 text-[13px] lg:flex">
                @include('theme-kinari::partials.header-links', ['panel' => false, 'mark' => 'nav-page'])
            </nav>
            <div class="ml-auto shrink-0">
                @include('theme-kinari::partials.header-tools', ['searchOnPhone' => true])
            </div>
        </div>
    </header>
@else
    <header class="relative border-b border-line" data-test="header" data-pattern="{{ $pattern === 'centered' ? 'centered' : 'default' }}">
        {{-- 狭い画面では左右の列を中身（メニュー・会員とカートの入口）の幅にし、店の名前は真ん中で折り返す（長い名前が入口に重ならない） --}}
        <div @class([
            'mx-auto grid max-w-[1360px] grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-3 px-5 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] sm:gap-4 sm:px-8',
            'min-h-19' => $pattern !== 'centered',
            'min-h-24 py-3' => $pattern === 'centered',
        ])>
            <div class="flex items-center gap-7">
                {{-- メニュー（今までの形では、スマホの店内の案内がここだけになる） --}}
                <details class="-ml-1" data-motion-menu data-test="menu">
                    <summary class="flex size-11 cursor-pointer list-none items-center justify-center [&::-webkit-details-marker]:hidden" aria-label="メニュー">@include('theme-kinari::partials.icon', ['name' => 'menu', 'size' => 22])</summary>
                    <nav aria-label="メニュー" class="absolute inset-x-0 top-full z-40 flex flex-col border-b border-line bg-canvas px-5 py-3 text-sm sm:px-8" data-motion-menu-panel>
                        @include('theme-kinari::partials.header-links', ['panel' => true, 'mark' => 'menu-nav-page'])
                    </nav>
                </details>
                @if ($pattern !== 'centered')
                    <nav aria-label="店内の案内" class="hidden flex-wrap items-center gap-7 text-[13px] md:flex">
                        @include('theme-kinari::partials.header-links', ['panel' => false, 'mark' => 'nav-page'])
                    </nav>
                @endif
            </div>
            <a href="{{ route('storefront.home') }}" @class([
                'font-display min-w-0 text-center leading-tight [overflow-wrap:anywhere]',
                'text-[22px] tracking-[0.18em] sm:text-[26px]' => $pattern !== 'centered',
                'text-[24px] tracking-[0.2em] sm:text-[34px]' => $pattern === 'centered',
            ]) data-test="shop-logo">{{ $shop->name }}</a>
            @include('theme-kinari::partials.header-tools', ['searchOnPhone' => $pattern === 'centered'])
        </div>
    </header>
@endif
