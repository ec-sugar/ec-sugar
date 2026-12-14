<?php

declare(strict_types=1);

namespace App\Storefront\View;

use App\Core\Plugin\Manifest\PageKind;
use App\Core\Theme\ThemeDefinition;

/**
 * ページの移り変わり（ブラウザの View Transitions の、別の文書をまたぐ形。ADR 0028 の 4）を、この画面で入れるか。
 *
 * 移り変わりは、前の画面と次の画面の**両方**が CSS の `@view-transition { navigation: auto; }` を持つ時だけ起きる。
 * その CSS（resources/storefront/page-transition.css）を、ふつうの画面（PageKind::General）にだけ核の部品 `<x-storefront::page-transition />` が読む。
 * 個人情報の画面（注文の入力・確認・受け付け・ご注文の確認・マイページ。Purchase と Private）は読まないので、その画面へ入る時も出る時も
 * ふつうに移る（JS が無くても同じ。書き忘れた画面は Private＝読まない側に倒れる）。プレビューと、強さ none のテーマでも読まない。
 * 動きを減らす設定と、View Transitions の無いブラウザでは、CSS の側で何も起きない
 */
final class PageTransition
{
    /** Vite の入口（vite.config.js） */
    public const string STYLESHEET = 'resources/storefront/page-transition.css';

    public static function allows(PageKind $kind, ThemeDefinition $theme, bool $preview): bool
    {
        return $kind === PageKind::General && ! $preview && $theme->motion !== 'none';
    }

    /**
     * 今の要求の画面で入れるか（StorefrontView が描く前に決めて、要求に置く。置いていない画面〔エラーなど〕は入れない）
     */
    public static function current(): bool
    {
        return request()->attributes->get(self::class) === true;
    }

    public static function remember(PageKind $kind, ThemeDefinition $theme, bool $preview): void
    {
        request()->attributes->set(self::class, self::allows($kind, $theme, $preview));
    }
}
