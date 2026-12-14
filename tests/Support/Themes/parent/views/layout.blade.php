{{-- テスト用の親テーマ。子テーマは外枠を持たないので、子で描く時もこの外枠を使う。自分の部品は自分の名前空間で書く --}}
<!DOCTYPE html>
<html lang="ja" data-motion="{{ $theme->motion }}" data-sugar-font="{{ $themeStyle->font ?? '' }}" data-sugar-radius="{{ $themeStyle->radius ?? '' }}">
<head><meta charset="utf-8"><title>@yield('title', $shop->name)</title>@vite([...$theme->stylesheets(), $storefrontScript])<x-storefront::theme-style /></head>
<body>
    @include('theme-parent::partials.badge')
    <main id="main" data-test="parent-layout">@yield('content')</main>
    <x-storefront.apps :apps="$apps" />
</body>
</html>
