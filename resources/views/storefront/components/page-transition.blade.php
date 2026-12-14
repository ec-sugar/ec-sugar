{{--
    ページの移り変わり（ブラウザの View Transitions。核の部品。テーマ API 2 の付け足し。ADR 0028 の 4）。
    テーマは layout の <head> に、テーマの CSS の @vite の後へ 1 行置くだけ:
        <x-storefront::page-transition />
    中身は核が決める: ふつうの画面（トップ・商品の一覧と詳細・カート・自由なページなど）でだけ、移り変わりを入れる CSS
    （resources/storefront/page-transition.css。`@view-transition { navigation: auto; }`）を <link> で読む。
    個人情報の画面（注文の入力・確認・受け付け・ご注文の確認・マイページ）・プレビュー・強さ none のテーマでは何も出さない。
    移り変わりは前の画面と次の画面の両方が読んだ時だけ起きるので、個人情報の画面へ入る時も出る時もふつうに移る（App\Storefront\View\PageTransition）。
    インラインの style は使わない（ショップの CSP は style-src 'self'）
--}}
@if (\App\Storefront\View\PageTransition::current())
    <link rel="stylesheet" href="{{ \Illuminate\Support\Facades\Vite::asset(\App\Storefront\View\PageTransition::STYLESHEET) }}" data-sugar-page-transition>
@endif
