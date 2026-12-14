<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Core\Inventory\Models\Location;
use App\Core\Inventory\Services\StockService;
use App\Core\Listing\Enums\ListingStatus;
use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\Seller;
use App\Core\Listing\Services\ListingImageService;
use App\Core\Plugin\Manifest\PageKind;
use App\Core\Theme\ThemeDefinition;
use App\Core\Theme\ThemeRegistry;
use App\Models\Tenant;
use App\Storefront\Catalog\ListingPhoto;
use App\Storefront\View\PageTransition;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Blade;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeMedia;
use Tests\Support\MakesImages;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * 写真のスライダーとページの移り変わり（ADR 0028 の 4「動きの部品も核が持つ」）。
 * どちらも核の部品で、テーマは部品を置いて印と変数で選ぶだけ。スライダーは JS が無くても横のスクロールで全部の写真に届き、
 * 前後のボタンと点は JS が出す。移り変わりはふつうの画面だけで、個人情報の画面（Purchase・Private）では CSS を読まない
 */
final class PhotoSliderTest extends TestCase
{
    use DatabaseTruncation;
    use MakesImages;
    use WithTenants;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        FakeMedia::fake();
    }

    protected function tearDown(): void
    {
        $this->deleteTenants();

        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /**
     * 2 枚以上: カルーセルの区域・写真ごとの「n 枚中 m 枚目」・前後のボタンと点（JS が出すまで hidden）・読み上げの位置（最初は空）。
     * 1 枚目だけが種類の写真の印と先に読む印を持ち、ほかは遅れて読む。値はすべてエスケープする
     */
    public function test_the_slider_for_several_photos(): void
    {
        $html = $this->slider([
            new ListingPhoto('01SLIDEA', '墨の<b>エプロン</b>', 1200, 1500),
            new ListingPhoto('01SLIDEB', '生成り', 1200, 1500),
            new ListingPhoto('01SLIDEC', 'からし', 800, 800),
        ], '<i>エプロン</i>', ['data-test' => 'product-photos']);

        $this->assertMatchesRegularExpression('#<div data-photo-slider="" data-photo-slider-wide="stack" data-test="product-photos"\s+role="region" aria-roledescription="カルーセル" aria-label="&lt;i&gt;エプロン&lt;/i&gt;の写真">#', $html);
        $this->assertSame(3, substr_count($html, 'data-photo-slider-slide role="group" aria-roledescription="スライド"'));
        $this->assertStringContainsString('aria-label="3 枚中 1 枚目"', $html);
        $this->assertStringContainsString('aria-label="3 枚中 3 枚目"', $html);
        $this->assertStringContainsString('<div id="photo-slider-01SLIDEA" data-photo-slider-track tabindex="0">', $html);

        // 種類の写真の印と先に読む印は 1 枚目だけ。2 枚目からは遅れて読む
        $this->assertSame(1, substr_count($html, 'data-variant-photo'));
        $this->assertSame(1, substr_count($html, 'fetchpriority="high"'));
        $this->assertSame(2, substr_count($html, 'loading="lazy"'));
        $this->assertLessThan(strpos($html, '01SLIDEB/large'), strpos($html, 'data-variant-photo'));
        $this->assertStringContainsString('alt="墨の&lt;b&gt;エプロン&lt;/b&gt;"', $html);
        $this->assertStringNotContainsString('<b>', $html);

        // 前後のボタン・点・今の位置は、JS が動くまで隠す（JS が無ければ横のスクロールで送る）。ボタンには名前、点は 1 枚目が今
        $this->assertMatchesRegularExpression('#<button type="button" data-photo-slider-prev aria-controls="photo-slider-01SLIDEA" aria-label="前の写真" aria-disabled="true" hidden>#', $html);
        $this->assertMatchesRegularExpression('#<button type="button" data-photo-slider-next aria-controls="photo-slider-01SLIDEA" aria-label="次の写真" hidden>#', $html);
        $this->assertStringContainsString('<div data-photo-slider-nav hidden>', $html);
        $this->assertSame(3, substr_count($html, 'data-photo-slider-dot='));
        $this->assertSame(1, substr_count($html, 'aria-current="true"'));
        $this->assertMatchesRegularExpression('#aria-label="1 枚目の写真"\s+aria-current="true"#', $html);
        $this->assertStringContainsString('<span data-photo-slider-count aria-hidden="true">1 / 3</span>', $html);
        $this->assertStringContainsString('<span data-photo-slider-status role="status"></span>', $html);
        // 部品は見た目の class とインラインの style を持たない（見た目はテーマの変数と核の CSS）
        $this->assertStringNotContainsString('class=', $html);
        $this->assertStringNotContainsString('style=', $html);
    }

    /**
     * 1 枚なら今までと同じ 1 枚の見え方（区域・ボタン・点・キーボードの止まり先を出さない）。写真が無ければ「写真なし」の枠。
     * パソコンの幅の見せ方は stack か slide だけで、ほかの値は stack に倒す
     */
    public function test_one_photo_no_photo_and_the_wide_choice(): void
    {
        $one = $this->slider([new ListingPhoto('01ONLY', '正面', 600, 800)], 'マグ', ['wide' => 'slide']);
        $this->assertStringContainsString('data-photo-slider-wide="slide"', $one);
        $this->assertSame(1, substr_count($one, '<img '));
        $this->assertStringContainsString('data-variant-photo', $one);
        $this->assertStringContainsString('fetchpriority="high"', $one);
        foreach (['role="region"', 'aria-roledescription', 'data-photo-slider-prev', 'data-photo-slider-nav', 'data-photo-slider-status', 'tabindex'] as $absent) {
            $this->assertStringNotContainsString($absent, $one, $absent);
        }

        $none = $this->slider([], 'マグ', ['wide' => 'sideways"><script>']);
        $this->assertStringContainsString('data-photo-slider-wide="stack"', $none);
        $this->assertStringContainsString('<div data-photo-slider-none><span aria-hidden="true">写真なし</span></div>', $none);
        $this->assertStringNotContainsString('<img', $none);
        $this->assertStringNotContainsString('<script>', $none);
    }

    /**
     * 4 つの公式テーマの商品の画面は、写真をスライダーの部品で描く（スマホはスライダー、パソコンは縦に並べる＝stack）。
     * 写真の並び順のまま、種類の写真の印は 1 枚目に 1 つ。写真の無い商品は「写真なし」
     */
    public function test_every_official_theme_draws_the_product_photos_with_the_slider(): void
    {
        $this->tenant('psa');
        [$many, $none, $photos] = $this->inside('psa', function (): array {
            $listing = $this->listing('帆布のトート');
            $photos = [$this->photo($listing, '正面'), $this->photo($listing, '横'), $this->photo($listing, '中')];
            app(StockService::class)->receive($listing, Location::query()->firstOrFail(), 2);

            return [$listing->id, $this->listing('写真の無い品')->id, $photos];
        });

        foreach (app(ThemeRegistry::class)->names() as $theme) {
            Tenant::query()->findOrFail('psa')->forceFill(['theme' => $theme])->save();
            $html = (string) $this->page('psa', "/products/{$many}")->assertOk()->getContent();

            $this->assertMatchesRegularExpression('#<div data-photo-slider="" data-photo-slider-wide="stack" data-test="product-photos"\s+role="region" aria-roledescription="カルーセル" aria-label="帆布のトートの写真">#', $html, $theme);
            $this->assertSame(3, substr_count($html, 'data-photo-slider-slide role="group"'), $theme);
            $this->assertSame(1, substr_count($html, 'data-variant-photo'), $theme);
            $this->assertLessThan(strpos($html, $photos[1]), strpos($html, $photos[0]), $theme);
            $this->assertLessThan(strpos($html, $photos[2]), strpos($html, $photos[1]), $theme);

            $empty = (string) $this->page('psa', "/products/{$none}")->assertOk()->getContent();
            $this->assertStringContainsString('<div data-photo-slider-none><span aria-hidden="true">写真なし</span></div>', $empty, $theme);
        }

        // テーマは写真の並びを自分で持たない（部品の 1 か所）
        foreach (glob(base_path('plugins/theme-*/resources/views/product.blade.php')) ?: [] as $file) {
            $source = (string) file_get_contents($file);
            $this->assertStringContainsString('<x-storefront::photo-slider :photos="$product->photos"', $source, $file);
            $this->assertStringNotContainsString('@forelse ($product->photos', $source, $file);
        }
    }

    /**
     * ページの移り変わりの CSS（@view-transition）は、ふつうの画面でだけ読む。注文の入力・確認・受け付け・ご注文の確認・マイページなど
     * 個人情報の画面（Purchase・Private）・プレビュー・強さ none では読まない（移り変わりは両方の画面が読んだ時だけ起きるので、入る時も出る時も静か）
     */
    public function test_page_transitions_are_only_on_general_pages(): void
    {
        foreach (glob(base_path('plugins/theme-*/resources/views/layout.blade.php')) ?: [] as $layout) {
            $this->assertStringContainsString('<x-storefront::page-transition />', (string) file_get_contents($layout), $layout);
        }

        $this->tenant('ptr');
        $id = $this->inside('ptr', fn (): string => $this->listing('帆布のトート')->id);

        foreach (['/', '/products', "/products/{$id}", '/cart'] as $path) {
            $this->assertStringContainsString('data-sugar-page-transition', (string) $this->page('ptr', $path)->assertOk()->getContent(), $path);
        }

        // ご注文の確認（メールアドレスを入れる）・会員のログイン（核の画面）は個人情報の画面
        foreach (['/orders', '/account/login'] as $path) {
            $html = (string) $this->page('ptr', $path)->assertOk()->getContent();
            $this->assertStringNotContainsString('data-sugar-page-transition', $html, $path);
            $this->assertStringNotContainsString('view-transition', $html, $path);
        }

        // 画面の種類ごと（購入の完了〔Purchase〕・個人情報の画面〔Private〕・プレビュー・強さ none）
        $theme = app(ThemeRegistry::class)->get('default');
        $none = new ThemeDefinition($theme->name, $theme->label, $theme->themeApi, $theme->views, $theme->stylesheet, motion: 'none');
        $this->assertTrue(PageTransition::allows(PageKind::General, $theme, preview: false));
        $this->assertFalse(PageTransition::allows(PageKind::Purchase, $theme, preview: false));
        $this->assertFalse(PageTransition::allows(PageKind::Private, $theme, preview: false));
        $this->assertFalse(PageTransition::allows(PageKind::General, $theme, preview: true));
        $this->assertFalse(PageTransition::allows(PageKind::General, $none, preview: false));
        // 画面の種類を決めていない要求（エラーなど）は読まない側に倒れる
        request()->attributes->remove(PageTransition::class);
        $this->assertSame('', trim(Blade::render('<x-storefront::page-transition />')));
        PageTransition::remember(PageKind::General, $theme, preview: false);
        $this->assertStringContainsString('data-sugar-page-transition', Blade::render('<x-storefront::page-transition />'));

        // CSS: 移り変わりは「動きを減らす」を選んでいない時だけ。スライダーのなめらかなスクロールも同じ。自動で送る仕組みは持たない
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path('storefront/page-transition.css')));
        $this->assertMatchesRegularExpression('#^\s*@media \(prefers-reduced-motion: no-preference\) \{\s*@view-transition \{\s*navigation: auto;#', $css);
        $this->assertSame(1, substr_count($css, '@media'));
        $slider = (string) file_get_contents(resource_path('storefront/photo-slider.css'));
        $this->assertMatchesRegularExpression('#@media \(prefers-reduced-motion: no-preference\) \{\s*:where\(:root:not\(\[data-motion="none"\]\) \[data-photo-slider-track\]\) \{\s*scroll-behavior: smooth;#', $slider);
        // overscroll-behavior を数えない（前に「-」か英字が付くものは別のプロパティ）
        $this->assertSame(1, preg_match_all('/(?<![-a-z])scroll-behavior\s*:/', $slider));
        $script = (string) file_get_contents(resource_path('storefront/photo-slider.js'));
        $this->assertStringNotContainsString('setInterval', $script);
        $this->assertStringContainsString("motionLevel() === 'none' ? 'auto' : 'smooth'", $script);
    }

    /**
     * @param  list<ListingPhoto>  $photos
     * @param  array<string, string>  $attributes
     */
    private function slider(array $photos, string $title, array $attributes = []): string
    {
        $extra = implode(' ', array_map(static fn (string $name): string => "{$name}=\"{{ \$attrs['{$name}'] }}\"", array_keys($attributes)));

        return Blade::render("<x-storefront::photo-slider :photos=\"\$photos\" :title=\"\$title\" {$extra} />", ['photos' => $photos, 'title' => $title, 'attrs' => $attributes]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function page(string $tenant, string $path): TestResponse
    {
        $response = $this->get("http://{$tenant}.localhost{$path}");
        tenancy()->end();

        return $response;
    }

    private function listing(string $title): Listing
    {
        return Listing::create(['seller_id' => Seller::query()->value('id'), 'kind' => 'product', 'title' => $title, 'unit_amount' => 4800, 'status' => ListingStatus::Active]);
    }

    private function photo(Listing $listing, string $alt): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ps');
        file_put_contents($path, $this->jpeg(40, 50));
        $this->files[] = $path;

        return app(ListingImageService::class)->add($listing, $path, $alt)->id;
    }
}
