<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Core\Inventory\Models\Location;
use App\Core\Inventory\Services\StockService;
use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\Seller;
use App\Core\Shop\Services\ShopSettingsService;
use App\Core\Theme\ThemeRegistry;
use App\Models\Tenant;
use App\Storefront\Cart\CartCookie;
use App\Storefront\View\StorefrontView;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RegistersSampleTheme;
use Tests\TestCase;

/**
 * 購入まわりの画面は核が持つ（ADR 0028 の 4）。カート・注文の入力・確認・ご注文の確認・特商法の表記は、
 * テーマが画面を持たなければ核の既定の画面（storefront.*）をテーマの外枠の中に描き、持てばテーマの画面で描く。
 * 公式テーマ 4 つは写しを消したので、核の画面で描く（テーマは CSS の変数で見た目を整える）
 */
final class PurchasePagesTest extends TestCase
{
    use DatabaseTruncation;
    use RegistersSampleTheme;

    /** 核の既定の画面を持つ購入まわりの画面 */
    private const array PURCHASE_PAGES = ['cart', 'checkout', 'checkout-confirm', 'checkout-complete', 'order-lookup', 'order', 'legal'];

    private Tenant $tenant;

    private ?string $token = null;

    private string $listingId;

    /** @var array<string, mixed> */
    private array $valid = [
        'buyer' => ['email' => 'hanako@example.com', 'name' => '山田 花子', 'phone' => '090-1234-5678', 'postal' => '150-0001', 'prefecture' => '東京都', 'city' => '渋谷区', 'line1' => '神宮前 1-2-3', 'line2' => ''],
        'same_as_buyer' => '1',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->registerSampleTheme();
        $this->registerBareTheme();
        $this->tenant = Tenant::create(['id' => 'ppg', 'name' => '店']);
        $this->tenant->domains()->create(['domain' => 'ppg.localhost']);
        $this->listingId = $this->inside(function (): string {
            $listing = Listing::create(['seller_id' => Seller::query()->value('id'), 'kind' => 'product', 'title' => 'ニット', 'unit_amount' => 9900, 'status' => 'active']);
            app(StockService::class)->receive($listing, Location::query()->firstOrFail(), 5);
            app(ShopSettingsService::class)->setShipping(['fee' => 550, 'free_over' => 11000]);

            return $listing->id;
        });
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        $this->tenant->delete();
        parent::tearDown();
    }

    public function test_a_theme_without_purchase_pages_gets_the_core_pages_inside_its_own_layout(): void
    {
        $this->tenant->forceFill(['theme' => 'bare'])->save();
        $bare = app(ThemeRegistry::class)->get('bare');

        foreach (self::PURCHASE_PAGES as $page) {
            $this->assertSame("storefront.{$page}", StorefrontView::viewFor($bare, $page), $page);
        }
        // テーマが必ず持つ画面は核に代わりが無い（テーマの画面の名前のまま）
        $this->assertSame('theme-bare::product', StorefrontView::viewFor($bare, 'product'));

        // 空のカート・特商法の表記・ご注文の確認: 核の画面を、テーマの外枠（data-test="bare-layout"）の中に描く
        $this->assertCorePage($this->send('GET', '/cart'), 'sugar-purchase--wide', ['data-test="cart-empty"']);
        $this->assertCorePage($this->send('GET', '/legal/commerce'), 'sugar-purchase--legal', ['data-test="legal-empty"', '特定商取引法に基づく表記']);
        $this->assertCorePage($this->send('GET', '/orders'), 'sugar-purchase--form', ['data-test="order-lookup"', 'name="order_number"', 'name="email"']);

        // 中身のあるカート: 核の JavaScript が読む印と、核の部品（クーポンの欄）がそろう
        $this->send('POST', '/cart/items', ['listing_id' => $this->listingId, 'quantity' => '1']);
        $this->assertCorePage($this->send('GET', '/cart'), 'sugar-purchase--wide', [
            'data-cart-page', 'data-test="cart-line"', 'data-cart-line-form', 'data-step-button="1"', 'data-cart-subtotal', 'data-test="coupon-form"', 'data-test="to-checkout"', '¥10,450',
        ]);

        // 注文の入力: ご依頼主とお届け先の住所の欄は 1 つの核の部品（名前・印・お届け先の autocomplete）
        $this->assertCorePage($this->send('GET', '/checkout'), 'sugar-purchase--wide', [
            'name="buyer[email]"', 'data-test="buyer-email"', 'name="buyer[name]"', 'data-test="buyer-postal"', 'data-postal-code', 'data-postal-prefecture',
            'name="recipient[line1]"', 'autocomplete="shipping postal-code"', 'data-same-as-buyer', 'data-recipient-fields', 'data-test="to-confirm"',
        ]);

        // 最終確認: 特商法の項目と合計
        $this->send('POST', '/checkout', $this->valid)->assertRedirect('http://ppg.localhost/checkout/confirm');
        $this->assertCorePage($this->send('GET', '/checkout/confirm'), 'sugar-purchase--confirm', [
            'data-test="confirm-line"', '〒150-0001 東京都渋谷区神宮前 1-2-3', 'data-test="confirm-total"', '¥10,450', 'お支払いの方法', 'data-test="back-to-input"',
        ]);
    }

    public function test_the_core_checkout_page_shows_the_errors_next_to_the_fields_and_keeps_the_values(): void
    {
        $this->tenant->forceFill(['theme' => 'bare'])->save();
        $this->send('POST', '/cart/items', ['listing_id' => $this->listingId, 'quantity' => '1']);

        // よくある失敗: 名前が空・電話の形が違う。入れ直しの値は残し、誤りは欄の下に（読み上げで欄と結ぶ）
        // 誤りは直前の画面へ戻すので、お客さんと同じく入力の画面を開いてから送る
        $this->send('GET', '/checkout')->assertOk();
        $this->send('POST', '/checkout', ['buyer' => [...$this->valid['buyer'], 'name' => '', 'phone' => '12345'], 'same_as_buyer' => '1'])
            ->assertRedirect('http://ppg.localhost/checkout');
        $html = (string) $this->send('GET', '/checkout')->assertOk()->getContent();
        $this->assertStringContainsString('data-test="checkout-errors"', $html);
        $this->assertMatchesRegularExpression('/id="buyer-name"[^>]*aria-invalid="true" aria-describedby="buyer-name-error"/s', $html);
        $this->assertStringContainsString('id="buyer-name-error" class="sugar-field__error" role="alert"', $html);
        $this->assertMatchesRegularExpression('/id="buyer-phone"[^>]*aria-invalid="true"/s', $html);
        $this->assertStringContainsString('value="hanako@example.com"', $html);
        $this->assertStringContainsString('value="渋谷区"', $html);
        // 誤りの無い欄は添え書き（郵便番号から住所が入る）
        $this->assertStringContainsString('7 桁を入力すると、住所が自動で入ります', $html);
    }

    public function test_a_theme_with_its_own_purchase_page_overrides_the_core_one(): void
    {
        $this->tenant->forceFill(['theme' => 'sample'])->save();
        $sample = app(ThemeRegistry::class)->get('sample');
        $this->assertSame('theme-sample::cart', StorefrontView::viewFor($sample, 'cart'));

        $this->send('POST', '/cart/items', ['listing_id' => $this->listingId, 'quantity' => '2']);
        $cart = (string) $this->send('GET', '/cart')->assertOk()->getContent();
        $this->assertStringContainsString('<h1 data-test="sample-cart">2</h1>', $cart);
        $this->assertStringNotContainsString('sugar-purchase', $cart);

        // 持っていない画面は核の画面のまま
        $this->assertCorePage($this->send('GET', '/legal/commerce'), 'sugar-purchase--legal', ['data-test="legal-empty"'], layout: null);
    }

    public function test_every_official_theme_draws_the_core_purchase_pages(): void
    {
        $this->send('POST', '/cart/items', ['listing_id' => $this->listingId, 'quantity' => '1']);
        $themes = app(ThemeRegistry::class);

        foreach (['default', 'kinari', 'fashion', 'botanica'] as $name) {
            $theme = $themes->get($name);

            // 写しは消した（同じ名前の画面を持てば核の画面より先に使われてしまう）
            foreach (self::PURCHASE_PAGES as $page) {
                $this->assertFalse(view()->exists($theme->view($page)), "{$name}: {$page}");
                $this->assertSame("storefront.{$page}", StorefrontView::viewFor($theme, $page), "{$name}: {$page}");
            }

            $this->tenant->forceFill(['theme' => $name])->save();
            // テーマの外枠（横から出るカート）の中に核の画面
            $this->assertCorePage($this->send('GET', '/cart'), 'sugar-purchase--wide', ['data-test="cart-line"', 'data-test="coupon-form"'], layout: 'data-cart-drawer');
            $this->assertCorePage($this->send('GET', '/checkout'), 'sugar-purchase--wide', ['data-test="buyer-name"', 'data-test="recipient-name"'], layout: 'data-cart-drawer');
            $this->assertCorePage($this->send('GET', '/orders'), 'sugar-purchase--form', ['data-test="order-lookup"'], layout: 'data-cart-drawer');
            $this->assertCorePage($this->send('GET', '/legal/commerce'), 'sugar-purchase--legal', ['data-test="legal-empty"'], layout: 'data-cart-drawer');
        }
    }

    /**
     * 核の画面が、テーマの外枠の中に描かれている
     *
     * @param  TestResponse<Response>  $response
     * @param  list<string>  $needles
     * @param  string|null  $layout  外枠の印（無ければ確かめない）
     */
    private function assertCorePage(TestResponse $response, string $modifier, array $needles, ?string $layout = 'data-test="bare-layout"'): void
    {
        $html = (string) $response->assertOk()->getContent();
        $this->assertStringContainsString("class=\"sugar-purchase {$modifier}\"", $html);

        if ($layout !== null) {
            $this->assertStringContainsString($layout, $html);
        }

        foreach ($needles as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
    }

    /**
     * Cookie（カートの印とセッション）を持ち越して送る
     *
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function send(string $method, string $path, array $data = []): TestResponse
    {
        if ($this->token !== null) {
            $this->withCookie(CartCookie::NAME, $this->token);
        }

        $url = "http://ppg.localhost{$path}";
        $response = $method === 'GET' ? $this->get($url) : $this->post($url, $data);
        tenancy()->end();
        $cookie = $response->getCookie(CartCookie::NAME);

        if ($cookie !== null) {
            $this->token = (string) $cookie->getValue();
        }

        return $response;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function inside(Closure $work): mixed
    {
        tenancy()->initialize($this->tenant);

        try {
            return $work();
        } finally {
            tenancy()->end();
        }
    }
}
