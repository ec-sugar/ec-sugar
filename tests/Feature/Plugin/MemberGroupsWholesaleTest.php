<?php

declare(strict_types=1);

namespace Tests\Feature\Plugin;

use App\Core\Inventory\Models\Location;
use App\Core\Inventory\Services\StockService;
use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\ListingVariant;
use App\Core\Listing\Models\Seller;
use App\Core\Party\Models\CustomerAccount;
use App\Core\Party\Services\CustomerAccounts;
use App\Core\Payment\Services\PaymentGatewayService;
use App\Core\Plugin\CatalogBrowse;
use App\Core\Plugin\MemberBenefits;
use App\Core\Plugin\MemberPricing;
use App\Core\Plugin\Services\PluginSettings;
use App\Core\Plugin\Services\PluginStates;
use App\Core\Shop\Services\ShopSettingsService;
use App\Core\Theme\ThemeRegistry;
use App\Models\Tenant;
use App\Storefront\Cart\Cart;
use App\Storefront\Cart\CartCookie;
use App\Storefront\Cart\CartException;
use App\Storefront\Cart\CartService;
use App\Storefront\Catalog\Catalog;
use App\Storefront\Catalog\CatalogFilters;
use App\Storefront\Catalog\ListingCard;
use App\Storefront\Checkout\CheckoutInput;
use App\Storefront\Checkout\CheckoutSummary;
use App\Storefront\Checkout\OrderException;
use App\Storefront\Checkout\PlaceOrder;
use App\Storefront\Members\LoginCodeMail;
use App\Storefront\Members\Member;
use App\Storefront\Members\MemberCookie;
use Carbon\CarbonImmutable;
use EcSugar\PluginFavorites\FavoriteNotices;
use EcSugar\PluginFavorites\Favorites;
use EcSugar\PluginMemberGroups\GroupDataPurger;
use EcSugar\PluginMemberGroups\Groups;
use EcSugar\PluginMemberGroups\Models\Group;
use EcSugar\PluginProductFeed\FeedBuilder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeStripe;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * App「会員グループ」の店まるごと卸の店（ADR 0114）。グループの会員でない人（ゲストも）には、商品は見せて値段を隠し、売らない。
 * 札・商品の画面・種類・カート・注文の確定・カートを通さない申し込みの入口・値段の帯と並べ替え・構造化データ・商品フィード。
 * 設定を切る・App を止める・グループから外された・案内の文
 */
final class MemberGroupsWholesaleTest extends TestCase
{
    use DatabaseTruncation;
    use WithTenants;

    private const string APP = 'member-groups';

    private const string HOST = 'http://mgw.localhost';

    /** ニット（定価 4,400 円、卸価格 3,000 円） */
    private string $knit;

    /** マフラー（定価 3,300 円。卸価格なし） */
    private string $scarf;

    private ?string $cartCookie = null;

    private ?string $memberCookie = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Cache::store()->flush();
        Mail::fake();
        FakeStripe::install();
        $this->tenant('mgw', 'かくざとう');
        [$this->knit, $this->scarf] = $this->inside('mgw', fn (): array => $this->prepare());
    }

    protected function tearDown(): void
    {
        Auth::forgetGuards();
        $this->deleteTenants();
        FakeStripe::reset();
        parent::tearDown();
    }

    public function test_a_wholesale_shop_hides_prices_from_guests_and_non_members_and_shows_them_to_group_members(): void
    {
        $this->inside('mgw', function (): void {
            [, $shop] = $this->groupWithMember('shop@example.com');

            // 卸の店にする前は、ゲストにも定価
            $this->assertSame(4400, $this->card($this->knit)->price);
            $this->wholesale(true);

            // ゲスト: 札・商品の画面・種類の額は 0 で、priceLabel() は案内の文（テーマが額を直に読んでも本当の額が出ない）
            foreach ([null, $this->member('plain@example.com')] as $viewer) {
                $this->login($viewer);
                $card = $this->card($this->knit);
                $this->assertSame([0, true, '会員さま限定の価格です', '会員さま限定の価格です', false], [$card->price, $card->priceHidden, $card->priceNotice, $card->priceLabel(), $card->priceVaries]);
                $product = app(Catalog::class)->product($this->knit);
                $this->assertNotNull($product);
                $this->assertSame([0, true, 0], [$product->card->price, $product->card->priceHidden, $product->maxQuantity]);
                // 在庫の具合は今までどおり（「売り切れ」にしない）
                $this->assertSame(ListingCard::IN_STOCK, $product->card->availability);
                $this->assertSame([], app(Catalog::class)->purchasableVariants([$this->variant($this->knit)->id]));
                $this->assertTrue(app(MemberBenefits::class)->withholds($this->knit, $viewer?->id));
            }

            // グループの会員: 卸価格の種類は卸価格、卸価格の無い商品は定価で、買える
            $this->login($shop);
            $this->assertSame([3000, false], [$this->card($this->knit)->price, $this->card($this->knit)->priceHidden]);
            $this->assertSame([3300, false], [$this->card($this->scarf)->price, $this->card($this->scarf)->priceHidden]);
            $this->assertSame('¥3,300', $this->card($this->scarf)->priceLabel());
            $this->assertGreaterThan(0, app(Catalog::class)->product($this->knit)?->maxQuantity);
            $this->assertArrayHasKey($this->variant($this->scarf)->id, app(Catalog::class)->purchasableVariants([$this->variant($this->scarf)->id]));
            $this->assertFalse(app(MemberBenefits::class)->withholds($this->knit, $shop->id));

            // 店の内側の処理（forShop）は隠さない
            $this->login(null);
            $this->assertFalse(app(Catalog::class)->forShop()->hidesPrices());
        });
    }

    public function test_the_cart_and_the_order_refuse_people_whose_prices_are_hidden_even_after_confirming(): void
    {
        $this->inside('mgw', function (): void {
            [, $shop] = $this->groupWithMember('shop@example.com');
            $this->wholesale(true);

            // ゲストはカートに入れられない（店の案内の文で断る）
            $this->login(null);

            try {
                $this->cart([$this->scarf => 1]);
                $this->fail('値段を隠す相手がカートに入れられた');
            } catch (CartException $e) {
                $this->assertSame('会員さま限定の価格です。カートに入れられるのは、お取引のある会員さまだけです。', $e->getMessage());
            }

            // 会員が入れて確かめた後に、グループから外された: カートの行は止まり、注文は確定しない
            $this->login($shop);
            $cart = $this->cart([$this->knit => 2, $this->scarf => 1]);
            $input = $this->input('shop@example.com');
            $fingerprint = CheckoutSummary::fingerprintOf(app(CartService::class)->view($cart, $input->destination(), 'shop@example.com', $input->pointsRequested()));
            app(Groups::class)->leave($shop->id, 'test');
            app(MemberPricing::class)->forget();
            $view = app(CartService::class)->view($cart);
            $this->assertCount(2, $view->lines);

            foreach ($view->lines as $line) {
                $this->assertFalse($line['purchasable']);
                $this->assertSame('会員さま限定の価格です。カートに入れられるのは、お取引のある会員さまだけです。', $line['notice']);
                $this->assertSame('お取引のある会員さま向けの商品', $line['title']);
            }

            $this->expectException(OrderException::class);
            app(PlaceOrder::class)->place($cart, $input, $this->key(), $fingerprint);
        });
    }

    public function test_turning_the_setting_off_shows_prices_and_stopping_the_app_hides_them_from_everyone(): void
    {
        $this->inside('mgw', function (): void {
            [, $shop] = $this->groupWithMember('shop@example.com');

            // 卸の店のまま App を止めた: グループの会員だった人にも、どなたにも値段を見せない（グループが読めない）
            $this->wholesale(true);
            app(PluginStates::class)->set(self::APP, false, 'test');

            foreach ([null, $shop] as $viewer) {
                $this->login($viewer);
                $this->assertTrue($this->card($this->scarf)->priceHidden);
            }

            // 卸の店を切ってから止めた店は、ふつうの店（どなたにも定価）
            $this->wholesale(false);

            foreach ([null, $shop] as $viewer) {
                $this->login($viewer);
                $this->assertSame([3300, false], [$this->card($this->scarf)->price, $this->card($this->scarf)->priceHidden]);
                $this->assertSame(4400, $this->card($this->knit)->price);
            }
        });
    }

    public function test_price_bands_and_price_sorts_are_not_offered_to_people_whose_prices_are_hidden(): void
    {
        $this->inside('mgw', function (): void {
            $this->wholesale(true);
            $this->login(null);
            $request = Request::create('/products?sort=price_asc');
            $hidden = CatalogFilters::from($request, app(CatalogBrowse::class), true);
            $this->assertSame([], $hidden->bands);
            $this->assertArrayNotHasKey('price_asc', $hidden->sorts());
            $this->assertArrayNotHasKey('price_desc', $hidden->sorts());
            $this->assertArrayHasKey('new', $hidden->sorts());
            $shown = CatalogFilters::from($request, app(CatalogBrowse::class));
            $this->assertArrayHasKey('price_asc', $shown->sorts());
        });

        // 一覧の画面にも値段の順の選択肢を出さず、URL で頼まれても既定の並び
        $list = (string) $this->send('GET', '/products?sort=price_asc')->assertOk()->getContent();
        $this->assertStringNotContainsString('価格の安い順', $list);
        $this->assertStringNotContainsString('¥4,400', $list);
        $this->assertStringNotContainsString('¥3,300', $list);
    }

    public function test_every_official_theme_shows_the_notice_instead_of_the_price_and_the_cart_button(): void
    {
        $this->inside('mgw', function (): void {
            $this->groupWithMember('shop@example.com');
            $this->wholesale(true);
        });

        foreach (app(ThemeRegistry::class)->names() as $theme) {
            Tenant::query()->findOrFail('mgw')->forceFill(['theme' => $theme])->save();
            $this->memberCookie = null;
            $this->cartCookie = null;

            // ゲスト: 値段・税込・カートのボタン・売り切れの代わりに案内とログインのリンク。構造化データに値段を入れない
            $page = (string) $this->send('GET', "/products/{$this->knit}")->assertOk()->getContent();
            $this->assertStringContainsString('data-test="price-gate"', $page, $theme);
            $this->assertStringContainsString('data-test="price-gate-login"', $page, $theme);
            $this->assertStringContainsString('会員さま限定の価格です', $page, $theme);
            $this->assertStringNotContainsString('data-test="add-to-cart"', $page, $theme);
            $this->assertStringNotContainsString('売り切れ', $page, $theme);
            $this->assertStringNotContainsString('4,400', $page, $theme);
            $this->assertStringNotContainsString('税込', $page, $theme);
            $this->assertStringContainsString('"@type":"Product"', $page, $theme);
            $this->assertStringNotContainsString('"offers"', $page, $theme);
            $this->assertStringNotContainsString('"price"', $page, $theme);

            // 一覧の札も
            $list = (string) $this->send('GET', '/products')->assertOk()->getContent();
            $this->assertStringContainsString('会員さま限定の価格です', $list, $theme);
            $this->assertStringNotContainsString('4,400', $list, $theme);

            // カートに入れる経路も断る
            $this->send('POST', '/cart/items', ['listing_id' => $this->scarf, 'quantity' => '1'])->assertRedirect();
            $this->assertStringContainsString('カートに入れられるのは、お取引のある会員さまだけです。', (string) $this->send('GET', '/cart')->getContent(), $theme);
        }

        // グループに入っていない会員にはマイページへのリンク（お取引のお申し込みの入口）
        Tenant::query()->findOrFail('mgw')->forceFill(['theme' => 'default'])->save();
        $this->memberCookie = null;
        $this->signIn('plain@example.com');
        $page = (string) $this->send('GET', "/products/{$this->knit}")->assertOk()->getContent();
        $this->assertStringContainsString('data-test="price-gate-account"', $page);
        $this->assertStringNotContainsString('4,400', $page);

        // グループの会員: 卸価格とカートのボタン。構造化データにも見ている人の値段
        $this->memberCookie = null;
        $this->signIn('shop@example.com');
        $page = (string) $this->send('GET', "/products/{$this->knit}")->assertOk()->getContent();
        $this->assertStringContainsString('¥3,000', $page);
        $this->assertStringContainsString('data-test="add-to-cart"', $page);
        $this->assertStringNotContainsString('data-test="price-gate"', $page);
        $this->assertStringContainsString('"price":3000', $page);
    }

    public function test_the_product_feed_lists_no_product_of_a_shop_that_hides_prices_from_guests(): void
    {
        $this->inside('mgw', function (): void {
            [, $shop] = $this->groupWithMember('shop@example.com');
            $this->wholesale(true);
            // フィードはいつもゲストとして読む（会員がログインしていても）
            $this->login($shop);
            $result = app(FeedBuilder::class)->build();
            $this->assertSame([], $result->items);
            $this->assertSame(['prices_hidden'], array_values(array_unique(array_column($result->skipped, 'reason'))));
            $this->assertArrayHasKey('prices_hidden', FeedBuilder::REASONS);

            $this->wholesale(false);
            app(MemberPricing::class)->forget();
            $this->assertNotContains('prices_hidden', array_column(app(FeedBuilder::class)->build()->skipped, 'reason'));
        });
    }

    public function test_the_notice_comes_from_the_setting_and_falls_back_to_the_default(): void
    {
        $this->inside('mgw', function (): void {
            $this->wholesale(true, '法人さま向けの価格です。');
            $this->login(null);
            $this->assertSame('法人さま向けの価格です。', $this->card($this->knit)->priceLabel());

            // 末尾の「。」を重ねない
            try {
                $this->cart([$this->scarf => 1]);
                $this->fail('値段を隠す相手がカートに入れられた');
            } catch (CartException $e) {
                $this->assertSame('法人さま向けの価格です。カートに入れられるのは、お取引のある会員さまだけです。', $e->getMessage());
            }

            // 設定は 40 文字まで（41 文字は保存で断る）
            try {
                $this->wholesale(true, str_repeat('あ', 41));
                $this->fail('41 文字の案内を保存した');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }

            // 空なら既定の文
            $this->wholesale(true, '');
            $this->assertSame(MemberPricing::DEFAULT_NOTICE, $this->card($this->knit)->priceLabel());
        });
    }

    public function test_purging_the_app_data_is_refused_while_the_shop_is_wholesale_only(): void
    {
        $this->inside('mgw', function (): void {
            // 消すと設定の行も消えて、どなたにも価格を表示し販売する店に戻るので、オンの間は断る
            $this->wholesale(true);
            $this->assertStringContainsString('「卸の店にする」がオンのままです', (string) app(GroupDataPurger::class)->refusal());
            $this->wholesale(false);
            $this->assertNull(app(GroupDataPurger::class)->refusal());
        });
    }

    public function test_hidden_prices_are_not_told_as_a_price_drop_to_favorites(): void
    {
        $this->inside('mgw', function (): void {
            app(PluginStates::class)->set('favorites', true, 'test');
            $fan = $this->member('fan@example.com');
            app(Favorites::class)->add($fan->id, $this->knit);
            app(Favorites::class)->choose($fan->id, true, true);
            $this->login(null);
            $this->assertSame(0, app(FavoriteNotices::class)->run(CarbonImmutable::now())['changed']);
            $this->assertSame(4400, (int) DB::table('favorites_prices')->where('listing_id', $this->knit)->value('price'));

            // 卸の店にした翌日: 札の額は 0 だが、値下げとは知らせない。控えも定価のまま
            $this->wholesale(true);
            $this->assertSame(0, app(FavoriteNotices::class)->run(CarbonImmutable::now()->addDay())['changed']);
            $this->assertSame(4400, (int) DB::table('favorites_prices')->where('listing_id', $this->knit)->value('price'));
        });
    }

    /**
     * @return array{0: Group, 1: CustomerAccount}
     */
    private function groupWithMember(string $email): array
    {
        $groups = app(Groups::class);
        $wholesale = $groups->create('卸', 'test');
        $groups->setPrice($this->variant($this->knit), $wholesale->id, 3000, 'test');
        $shop = $this->member($email);
        $groups->join($shop->id, $wholesale->id, 'test');

        return [$wholesale, $shop];
    }

    private function wholesale(bool $on, ?string $notice = null): void
    {
        app(PluginSettings::class)->update(self::APP, ['wholesale_only' => $on, ...($notice === null ? [] : ['price_notice' => $notice])], 'test');
        app(MemberPricing::class)->forget();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function prepare(): array
    {
        app(PaymentGatewayService::class)->configureStripe(['secret_key' => implode('_', ['sk', 'test', 'FakeForTestsOnly0001234']), 'webhook_secret' => implode('_', ['whsec', 'FakeForTestsOnly0001234'])]);
        app(ShopSettingsService::class)->setShipping(['fee' => 550, 'free_over' => 100000]);
        app(PluginStates::class)->set(self::APP, true, 'test');
        app(PluginStates::class)->set('product-feed', true, 'test');
        $ids = [];

        foreach ([['ニット', 4400], ['マフラー', 3300]] as [$title, $amount]) {
            $listing = Listing::create(['seller_id' => Seller::query()->value('id'), 'kind' => 'product', 'title' => $title, 'unit_amount' => $amount, 'status' => 'active']);
            app(StockService::class)->receive($listing, Location::query()->firstOrFail(), 200);
            $ids[] = $listing->id;
        }

        return [$ids[0], $ids[1]];
    }

    private function variant(string $listingId): ListingVariant
    {
        return ListingVariant::query()->where('listing_id', $listingId)->firstOrFail();
    }

    private function card(string $listingId): ListingCard
    {
        $card = collect(app(Catalog::class)->picked([$listingId]))->first();
        $this->assertNotNull($card);

        return $card;
    }

    private function member(string $email): CustomerAccount
    {
        $account = app(CustomerAccounts::class)->forEmail($email, 'test');
        CustomerAccount::query()->whereKey($account->id)->update(['member_since' => now()]);

        return CustomerAccount::query()->findOrFail($account->id);
    }

    private function login(?CustomerAccount $account): void
    {
        if ($account === null) {
            Auth::forgetGuards();
        } else {
            Auth::guard('customer')->setUser(new Member($account, 'mgw'));
        }

        app(MemberPricing::class)->forget();
    }

    /**
     * @param  array<string, int>  $items  商品 => 数
     */
    private function cart(array $items): Cart
    {
        $carts = app(CartService::class);
        [$cart] = $carts->create();

        foreach ($items as $listingId => $quantity) {
            $carts->add($cart, $this->variant($listingId)->id, $quantity);
        }

        return $cart;
    }

    private function input(string $email): CheckoutInput
    {
        $input = CheckoutInput::fromArray(['buyer' => ['email' => $email, 'name' => '山田 花子', 'phone' => '09012345678', 'postal' => '1500001', 'prefecture' => '東京都', 'city' => '渋谷区', 'line1' => '1', 'line2' => null], 'recipient' => null]);
        $this->assertNotNull($input);

        return $input;
    }

    private function key(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function signIn(string $email): void
    {
        $this->send('POST', '/account/login', ['email' => $email]);
        $this->send('POST', '/account/login/code', ['code' => Mail::sent(LoginCodeMail::class)->last()->code]);
        $this->assertNotNull($this->memberCookie);
    }

    /**
     * @param  array<string, string>  $data
     * @return TestResponse<Response>
     */
    private function send(string $method, string $path, array $data = []): TestResponse
    {
        if ($this->cartCookie !== null) {
            $this->withCookie(CartCookie::NAME, $this->cartCookie);
        } else {
            unset($this->defaultCookies[CartCookie::NAME]);
        }

        if ($this->memberCookie !== null) {
            $this->withCookie(MemberCookie::NAME, $this->memberCookie);
        } else {
            unset($this->defaultCookies[MemberCookie::NAME]);
        }

        if ($method !== 'GET') {
            $this->travel(7)->seconds();
        }

        $this->app['auth']->forgetGuards();
        app(MemberPricing::class)->forget();
        $response = $method === 'GET' ? $this->get(self::HOST.$path) : $this->post(self::HOST.$path, $data);
        tenancy()->end();
        $this->cartCookie = $response->getCookie(CartCookie::NAME)?->getValue() ?? $this->cartCookie;
        $member = $response->getCookie(MemberCookie::NAME);

        if ($member !== null) {
            $this->memberCookie = (string) $member->getValue() === '' ? null : (string) $member->getValue();
        }

        return $response;
    }
}
