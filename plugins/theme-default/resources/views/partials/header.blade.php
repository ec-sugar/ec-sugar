{{-- ヘッダー（セクション header。外枠が $sections から読む）。$pattern: default 今までの形（左にロゴ、真ん中に検索の欄、右に道具、下にメニュー）・
     centered ロゴを中央（左に開け閉めのメニュー、右に道具）・compact 細い 1 行（店の名前・メニュー・道具。狭い画面ではメニューを開け閉めに）。
     $showSearch・$showAccount は店の人が「出さない」を選んだときだけ false。カートはどの形でも出す（数の印は核の cart.js が書き換える）。
     $menu は店の人が入れたメニュー（文字と行き先のそろったものだけ。空なら今までの項目。partials.header-links） --}}
@if ($pattern === 'centered')
    <header class="relative border-b border-line" data-test="header" data-pattern="centered">
        <div class="mx-auto grid min-h-22 max-w-[1200px] grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-3 px-4 py-3 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] sm:px-6">
            {{-- <details> なので JS が無くても開け閉めでき、閉じる動きと Esc は核が付ける（resources/storefront/motion.js） --}}
            <details class="-ml-2 justify-self-start" data-motion-menu data-test="menu">
                <summary class="flex size-11 cursor-pointer list-none items-center justify-center [&::-webkit-details-marker]:hidden" aria-label="メニュー">@include('theme-default::partials.icon', ['name' => 'menu', 'size' => 22])</summary>
                <nav aria-label="メニュー" class="absolute inset-x-0 top-full z-40 flex flex-col border-b border-line bg-canvas px-4 py-3 text-sm font-medium sm:px-6" data-motion-menu-panel>
                    @include('theme-default::partials.header-links', ['mark' => 'menu-nav-page', 'linkClass' => 'inline-flex min-h-11 items-center'])
                </nav>
            </details>
            <a href="{{ route('storefront.home') }}" class="flex min-w-0 flex-col items-center gap-1.5 text-center text-ink hover:text-ink">
                @include('theme-default::partials.cube', ['tone' => 'mark', 'size' => 30])
                <span class="font-display text-lg leading-tight font-medium tracking-[0.12em] [overflow-wrap:anywhere] sm:text-2xl sm:tracking-[0.16em]">{{ $shop->name }}</span>
            </a>
            @include('theme-default::partials.header-tools', ['label' => false])
        </div>
    </header>
@elseif ($pattern === 'compact')
    <header class="relative border-b border-line" data-test="header" data-pattern="compact">
        <div class="mx-auto flex min-h-14 max-w-[1200px] items-center gap-3 px-4 py-1 sm:px-6 lg:gap-8">
            <details class="-ml-2 lg:hidden" data-motion-menu data-test="menu">
                <summary class="flex size-11 cursor-pointer list-none items-center justify-center [&::-webkit-details-marker]:hidden" aria-label="メニュー">@include('theme-default::partials.icon', ['name' => 'menu', 'size' => 20])</summary>
                <nav aria-label="メニュー" class="absolute inset-x-0 top-full z-40 flex flex-col border-b border-line bg-canvas px-4 py-3 text-sm font-medium sm:px-6" data-motion-menu-panel>
                    @include('theme-default::partials.header-links', ['mark' => 'menu-nav-page', 'linkClass' => 'inline-flex min-h-11 items-center'])
                </nav>
            </details>
            <a href="{{ route('storefront.home') }}" class="flex min-w-0 items-center gap-2 text-ink hover:text-ink">
                @include('theme-default::partials.cube', ['tone' => 'mark', 'size' => 22])
                <span class="font-display text-base leading-tight font-medium tracking-[0.12em] [overflow-wrap:anywhere]">{{ $shop->name }}</span>
            </a>
            {{-- 広い画面だけ 1 行に並べる（項目が多ければ折り返す。隠して減らさない） --}}
            <nav aria-label="店内の案内" class="hidden min-w-0 flex-1 flex-wrap gap-x-6 text-[13px] font-medium lg:flex">
                @include('theme-default::partials.header-links', ['mark' => 'nav-page', 'linkClass' => 'inline-flex min-h-11 items-center'])
            </nav>
            <div class="ml-auto shrink-0">
                @include('theme-default::partials.header-tools', ['label' => false])
            </div>
        </div>
    </header>
@else
    <header class="mx-auto flex max-w-[1200px] flex-col gap-3 px-4 pt-5 sm:px-6" data-test="header" data-pattern="default">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <a href="{{ route('storefront.home') }}" class="flex items-center gap-3 text-ink hover:text-ink">
                @include('theme-default::partials.cube', ['tone' => 'mark', 'size' => 34])
                <span class="font-display text-xl font-medium tracking-[0.12em] sm:text-2xl sm:tracking-[0.16em]">{{ $shop->name }}</span>
            </a>
            @if ($showSearch)
                {{-- スマホではロゴとカートを 1 行目、検索を 2 行目に --}}
                <form action="{{ route('storefront.products') }}" method="get" role="search" class="order-last flex h-11 basis-full items-center rounded-full border border-line pr-1 pl-4 sm:order-none sm:max-w-[260px] sm:flex-[1_1_200px]" data-test="header-search">
                    <label for="header-search" class="sr-only">商品を探す</label>
                    <input id="header-search" type="search" name="q" maxlength="100" placeholder="商品を探す" class="h-full min-w-0 flex-1 bg-transparent text-[13px] text-ink placeholder:text-ink-soft focus:outline-none">
                    <button type="submit" class="flex size-9 items-center justify-center rounded-full text-ink" aria-label="探す">@include('theme-default::partials.icon', ['name' => 'search'])</button>
                </form>
            @endif
            {{-- スマホでもロゴと同じ 1 行に収める（カートは絵柄と数だけ。読み上げの名前は aria-label に残す） --}}
            <div class="flex shrink-0 justify-end sm:flex-[1_1_200px]">
                @include('theme-default::partials.header-tools', ['label' => true, 'searchLink' => false])
            </div>
        </div>
        <nav aria-label="店内の案内" class="flex flex-wrap justify-center gap-x-7 text-[13px] font-medium">
            @include('theme-default::partials.header-links', ['mark' => 'nav-page', 'linkClass' => 'inline-flex min-h-11 items-center'])
        </nav>
    </header>
@endif
