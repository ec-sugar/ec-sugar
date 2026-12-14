<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Core\Theme\ThemeDefinition;
use App\Core\Theme\ThemeRegistry;
use App\Storefront\View\StorefrontView;
use App\Storefront\View\ThemeViews;
use Illuminate\Support\Facades\Blade;
use Tests\Support\RegistersSampleTheme;
use Tests\TestCase;

/**
 * 子テーマの画面の探し方（ADR 0028 の 2d）。子テーマで描く間だけ、子と親の名前空間が「子のフォルダ → 親のフォルダ」になる。
 * 親の画面の中の @include('theme-parent::…') も子の差し替えが効き、親そのもので描く時は子のフォルダが混ざらない（同じ処理で続けて描いても）。
 * DB を使わない（画面の名前を探して描くだけ）
 */
final class ParentThemeViewsTest extends TestCase
{
    use RegistersSampleTheme;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerParentThemes();
    }

    private static function draw(ThemeDefinition $theme, string $view): string
    {
        return ThemeViews::within($theme, static fn (): string => self::render($view));
    }

    /**
     * 名前で画面を描く（重ねの中でも外でも同じ描き方。名前はテスト用のテーマの名前空間なので、Blade の @include で渡す）
     */
    private static function render(string $view): string
    {
        return Blade::render('@include($view)', ['view' => $view]);
    }

    private static function exists(ThemeDefinition $theme, string $view): bool
    {
        return ThemeViews::within($theme, static fn (): bool => view()->exists($view));
    }

    public function test_the_parents_own_includes_pick_the_childs_partial_only_while_drawing_the_child(): void
    {
        $themes = app(ThemeRegistry::class);
        $child = $themes->get('child');
        $parent = $themes->get('parent');

        // 子で描く: 親の画面（teaser）の中の @include('theme-parent::partials.badge') が子の部品になる。子の名前空間からも親の画面が読める
        $this->assertStringContainsString('子の札', self::draw($child, 'theme-parent::teaser'));
        $this->assertStringContainsString('子の札', self::draw($child, 'theme-child::teaser'));
        // 親で描く: 同じ処理の続きでも、前に子で探した道筋（Blade が覚えた道筋）が残らない
        $this->assertStringContainsString('親の札', self::draw($parent, 'theme-parent::teaser'));
        $this->assertStringNotContainsString('子の札', self::draw($parent, 'theme-parent::teaser'));
        // 重ねの外（ほかの処理）でも親のまま
        $this->assertStringContainsString('親の札', self::render('theme-parent::teaser'));
        // もう一度子で描くと、また子の部品（覚えた道筋を重ねる時にも忘れる）
        $this->assertStringContainsString('子の札', self::draw($child, 'theme-parent::teaser'));

        // 子の中で親を描いても混ざらず、終われば子の重ねに戻る（入れ子）
        $nested = ThemeViews::within($child, static fn (): array => [
            self::draw($parent, 'theme-parent::teaser'),
            self::render('theme-parent::teaser'),
        ]);
        $this->assertStringContainsString('親の札', $nested[0]);
        $this->assertStringContainsString('子の札', $nested[1]);
        $this->assertStringContainsString('親の札', self::render('theme-parent::partials.badge'));
    }

    public function test_pages_are_looked_up_in_the_child_then_the_parent_then_the_core(): void
    {
        $themes = app(ThemeRegistry::class);
        $child = $themes->get('child');
        $parent = $themes->get('parent');

        // 子が持つ画面は子、持たない画面は親（子の名前空間のまま。描く時は親のフォルダから）
        $this->assertSame('theme-child::products', StorefrontView::viewFor($child, 'products'));
        $this->assertStringContainsString('data-test="child-products"', (string) file_get_contents(ThemeViews::within($child, static fn (): string => view()->getFinder()->find('theme-child::products'))));
        $this->assertStringEndsWith('/parent/views/home.blade.php', ThemeViews::within($child, static fn (): string => view()->getFinder()->find('theme-child::home')));
        // 核の画面のある名前（CORE_PAGES）: 子に無く親にあれば親の上書き、どちらにも無ければ核
        $this->assertSame('theme-child::cart', StorefrontView::viewFor($child, 'cart'));
        $this->assertStringEndsWith('/parent/views/cart.blade.php', ThemeViews::within($child, static fn (): string => view()->getFinder()->find('theme-child::cart')));
        $this->assertSame('storefront.legal', StorefrontView::viewFor($child, 'legal'));
        $this->assertSame('theme-parent::cart', StorefrontView::viewFor($parent, 'cart'));
        // 親で探すと、子だけが持つ画面は無い
        $this->assertFalse(self::exists($parent, 'theme-parent::sections.banner'));
        $this->assertTrue(self::exists($child, 'theme-parent::sections.banner'));
    }
}
