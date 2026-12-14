<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Theme\ThemeDefinition;
use App\Core\Theme\ThemeRegistry;
use Illuminate\Support\Facades\View;

/**
 * テスト用: 区画を宣言したテーマ（テーマ API 2）を登録する。今の公式テーマを 2 に移すまで（ADR 0028 区切り 2c）、区画の仕組みはこれで確かめる
 */
trait RegistersSampleTheme
{
    private function registerSampleTheme(): void
    {
        $dir = base_path('tests/Support/Themes/sample');
        View::addNamespace('theme-sample', "{$dir}/views");
        app(ThemeRegistry::class)->register(new ThemeDefinition('sample', 'テスト用のテーマ', 2, 'theme-sample', 'x.css', manifest: "{$dir}/theme.json"));
    }

    /**
     * 今の書き方のテーマ（pages を書かない決まった並び。自由なページの雛形も page の画面も持たない）。
     * 公式テーマは並びの形に移ったので（ADR 0039 区切り 4）、今の書き方の扱いはこれで確かめる
     */
    private function registerLegacyTheme(): void
    {
        $dir = base_path('tests/Support/Themes/legacy');
        View::addNamespace('theme-legacy', "{$dir}/views");
        app(ThemeRegistry::class)->register(new ThemeDefinition('legacy', '今の書き方のテスト用のテーマ', 2, 'theme-legacy', 'x.css', manifest: "{$dir}/theme.json"));
    }

    /**
     * 購入まわりの画面（カート・注文の入力と確認・ご注文の確認と状況・特商法の表記）を持たないテーマ（ADR 0028 の 4）。
     * 持つのはテーマが必ず持つ画面（layout・home・products・product・error）だけで、ほかは核の既定の画面で描かれる
     */
    private function registerBareTheme(): void
    {
        $dir = base_path('tests/Support/Themes/bare');
        View::addNamespace('theme-bare', "{$dir}/views");
        app(ThemeRegistry::class)->register(new ThemeDefinition('bare', '購入の画面を持たないテスト用のテーマ', 2, 'theme-bare', 'x.css', manifest: "{$dir}/theme.json"));
    }

    /**
     * 親テーマと子テーマ（ADR 0028 の 2d）。parent（バージョン 1.2.0）・その子 child（^1.0。変えたい画面と宣言だけ）・
     * 範囲の外の子 stray（^2.0。使えない）。子を親より先に登録する（サービスプロバイダの boot の順は決まっていない）
     */
    private function registerParentThemes(): void
    {
        $dir = base_path('tests/Support/Themes');
        View::addNamespace('theme-parent', "{$dir}/parent/views");
        View::addNamespace('theme-child', "{$dir}/child/views");
        $themes = app(ThemeRegistry::class);
        $themes->register(new ThemeDefinition('child', 'テスト用の子テーマ', 2, 'theme-child', 'child.css', manifest: "{$dir}/child/theme.json"));
        $themes->register(new ThemeDefinition('parent', 'テスト用の親テーマ', 2, 'theme-parent', 'parent.css', manifest: "{$dir}/parent/theme.json"));
        $themes->register(new ThemeDefinition('stray', '範囲の外の子テーマ', 2, 'theme-stray', null, manifest: "{$dir}/stray/theme.json"));
    }
}
