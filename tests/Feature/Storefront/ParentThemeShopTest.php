<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Core\Theme\Services\ThemeContentService;
use App\Core\Theme\ThemeRegistry;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RegistersSampleTheme;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * 子テーマの店のショップ（ADR 0028 の 2d）。子テーマは親の外枠と画面で描き、子が持つ画面・部品・区画の部品だけが差し替わる。
 * CSS は親を先に子を後に読む。同じ処理で親の店を続けて描いても子の画面は混ざらない。使えない子テーマを選んだ店は既定のテーマで描く
 */
final class ParentThemeShopTest extends TestCase
{
    use DatabaseTruncation;
    use RegistersSampleTheme;
    use WithTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // 外枠が @vite に渡した入口を、渡した順にそのまま書く偽物（CSS の順を見る。テストではビルドが無い）
        $this->swap(Vite::class, new class extends Vite
        {
            public function __invoke($entrypoints, $buildDirectory = null): HtmlString
            {
                return new HtmlString('<meta name="vite" content="'.e(implode(' ', (array) $entrypoints)).'">');
            }

            public function asset($asset, $buildDirectory = null): string
            {
                return '/build/'.$asset;
            }
        });
        $this->registerParentThemes();
    }

    protected function tearDown(): void
    {
        $this->deleteTenants();
        parent::tearDown();
    }

    /**
     * @return TestResponse<Response>
     */
    private function shop(string $id, string $path): TestResponse
    {
        $response = $this->get("http://{$id}.localhost{$path}");
        tenancy()->end();

        return $response;
    }

    /**
     * 区画の値を公開する（見本の値〔example〕は編集の画面で区画を足す時に入るだけで、値の無い店には出ない）
     *
     * @param  array<string, array<string, mixed>>  $sections
     */
    private function publish(string $id, string $theme, array $sections): void
    {
        $this->inside($id, function () use ($theme, $sections): void {
            $schema = app(ThemeRegistry::class)->get($theme)->schema();
            $service = app(ThemeContentService::class);
            $version = $service->saveDraft($theme, $schema, null, 0, $sections, 'test');
            $service->publish($theme, $schema, $version->id, $version->revision, 'test');
        });
    }

    public function test_a_shop_with_a_child_theme_is_drawn_with_the_parent_and_the_childs_changes(): void
    {
        $this->tenant('pta')->forceFill(['theme' => 'child'])->save();
        $this->tenant('ptb')->forceFill(['theme' => 'parent'])->save();
        // 子の店は子の宣言（hero に lead を足した・banner を足した）で、親の店は親の宣言で値を入れる
        $this->publish('pta', 'child', [
            'hero' => ['values' => ['heading' => '子の見本の見出し', 'lead' => '子の一言']],
            'notice' => ['values' => ['text' => '親のお知らせ']],
            'banner' => ['values' => ['text' => '子の帯']],
        ]);
        $this->publish('ptb', 'parent', [
            'hero' => ['values' => ['heading' => '親の見本の見出し']],
            'notice' => ['values' => ['text' => '親のお知らせ']],
        ]);

        $child = (string) $this->shop('pta', '/')->assertOk()->getContent();
        // 外枠は親、外枠の中の親の部品（@include('theme-parent::partials.badge')）は子の差し替え
        $this->assertStringContainsString('data-test="parent-layout"', $child);
        $this->assertStringContainsString('子の札', $child);
        $this->assertStringNotContainsString('親の札', $child);
        // 区画: 子が上書きした hero は子の部品と子の宣言の欄（lead）、親のままの notice は親の部品、子が足した banner は子の部品
        $this->assertStringContainsString('子のヒーロー: 子の見本の見出し / 子の一言', $child);
        $this->assertStringContainsString('親のお知らせ', $child);
        $this->assertStringContainsString('子の帯', $child);
        // CSS は親を先に、子を後に
        $this->assertStringContainsString('<meta name="vite" content="parent.css child.css resources/storefront/cart.js">', $child);
        $this->assertStringContainsString('data-motion="rich"', $child);

        // 同じ処理で親の店を描く: 子の部品・区画・CSS が混ざらない
        $parent = (string) $this->shop('ptb', '/')->assertOk()->getContent();
        $this->assertStringContainsString('親の札', $parent);
        $this->assertStringContainsString('親のヒーロー: 親の見本の見出し', $parent);
        foreach (['子の札', '子のヒーロー', '子の帯', 'child.css'] as $mixed) {
            $this->assertStringNotContainsString($mixed, $parent);
        }
        $this->assertStringContainsString('<meta name="vite" content="parent.css resources/storefront/cart.js">', $parent);
        $this->assertStringContainsString('data-motion="subtle"', $parent);

        // もう一度子の店（前に親で覚えた道筋が残らない）
        $this->assertStringContainsString('子の札', (string) $this->shop('pta', '/')->assertOk()->getContent());

        // 画面: 子が持つ一覧は子、持たないカートは親の上書き（子 → 親 → 核）、どちらも持たない特商法の表記は核
        $this->shop('pta', '/products')->assertOk()->assertSee('data-test="child-products"', false)->assertSee('子の札');
        $this->shop('pta', '/cart')->assertOk()->assertSee('data-test="parent-cart"', false)->assertSee('子の札');
        $this->shop('ptb', '/products')->assertOk()->assertSee('data-test="parent-products"', false)->assertDontSee('子の札');
    }

    public function test_a_shop_that_chose_a_child_theme_it_cannot_use_is_drawn_with_the_default_theme(): void
    {
        // 親のバージョンの範囲の外（stray）は、入っていないテーマと同じく既定のテーマで描く（店頭を止めない）
        $tenant = $this->tenant('ptc');
        $tenant->forceFill(['theme' => 'stray'])->save();
        $themes = app(ThemeRegistry::class);
        $this->assertSame(config('storefront.theme'), $themes->forTenant(Tenant::query()->findOrFail('ptc'))->name);
        $this->assertSame('child', $themes->forTenant(Tenant::query()->findOrFail('ptc')->forceFill(['theme' => 'child']))->name);

        $page = (string) $this->shop('ptc', '/')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-test="parent-layout"', $page);
        $this->assertStringContainsString('plugins/theme-default/resources/css/theme.css', $page);

        // コマンドからも選べない
        $this->artisan('storefront:theme', ['tenant' => 'ptc', 'theme' => 'stray'])->assertFailed();
    }
}
