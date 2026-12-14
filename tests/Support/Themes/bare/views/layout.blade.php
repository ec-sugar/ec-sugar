{{-- テスト用のテーマ（購入まわりの画面を持たない）。テーマが必ず持つ画面（layout・home・products・product・error）だけの最小の形 --}}
<!DOCTYPE html>
<html lang="ja" data-sugar-font="{{ $themeStyle->font ?? '' }}" data-sugar-radius="{{ $themeStyle->radius ?? '' }}">
<head><meta charset="utf-8"><title>@yield('title', $shop->name)</title>@vite([$storefrontScript])<x-storefront::theme-style /></head>
<body>
    <main id="main" data-test="bare-layout">@yield('content')</main>
    <x-storefront.apps :apps="$apps" />
</body>
</html>
