<?php

declare(strict_types=1);

namespace Tests\Feature\Plugin;

use App\Core\Discount\Models\CouponRedemption;
use App\Core\Discount\Services\CouponService;
use App\Core\Event\Models\DomainEvent;
use App\Core\Fulfillment\Models\Fulfillment;
use App\Core\Inventory\Models\Location;
use App\Core\Inventory\Services\StockService;
use App\Core\Listing\Enums\ListingStatus;
use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\ListingVariant;
use App\Core\Listing\Models\Seller;
use App\Core\Listing\Services\ListingService;
use App\Core\Listing\Services\VariantService;
use App\Core\Order\ReturnRequest;
use App\Core\Order\Services\OrderReturns;
use App\Core\Order\Services\SaleOrderService;
use App\Core\Party\Models\CustomerAccount;
use App\Core\Party\Services\CustomerAccounts;
use App\Core\Payment\Enums\ReturnReason;
use App\Core\Payment\Models\PaymentAttempt;
use App\Core\Payment\Services\PaymentGatewayService;
use App\Core\Payment\Services\PaymentNotices;
use App\Core\Payment\Services\PaymentService;
use App\Core\Plugin\MemberPricing;
use App\Core\Plugin\Services\PluginStates;
use App\Core\Shop\Services\ShopSettingsService;
use App\Core\Transaction\Models\Transaction;
use App\Storefront\Cart\Cart;
use App\Storefront\Cart\CartService;
use App\Storefront\Catalog\Catalog;
use App\Storefront\Catalog\ListingCard;
use App\Storefront\Checkout\CheckoutInput;
use App\Storefront\Checkout\CheckoutSummary;
use App\Storefront\Checkout\OrderException;
use App\Storefront\Checkout\PlaceOrder;
use App\Storefront\Members\Member;
use EcSugar\PluginMemberGroups\Groups;
use EcSugar\PluginMemberRanks\Ranks;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\FakeStripe;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * App「会員グループ」（ADR 0114）。グループの会員に種類ごとの卸価格を単価そのものとして出し・請求し、その明細には値引きを重ねない。
 * 表示と請求が同じ・定価の商品と混ざったカート・会員ランクの会員価格と同じ店で・確かめた後にグループから外された・
 * グループだけの商品・App を止めた・会員でなくなった・App が落ちた
 */
final class MemberGroupsAppTest extends TestCase
{
    use DatabaseTruncation;
    use WithTenants;

    private const string APP = 'member-groups';

    /** ニット（定価 4,400 円） */
    private string $knit;

    /** マフラー（定価 3,300 円。卸価格なし） */
    private string $scarf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Cache::store()->flush();
        Mail::fake();
        FakeStripe::install();
        $this->tenant('mga', 'かくざとう');
        [$this->knit, $this->scarf] = $this->inside('mga', fn (): array => $this->prepare());
    }

    protected function tearDown(): void
    {
        Auth::forgetGuards();
        $this->deleteTenants();
        FakeStripe::reset();
        parent::tearDown();
    }

    public function test_a_group_member_sees_and_pays_the_wholesale_price_and_others_see_the_list_price(): void
    {
        $this->inside('mga', function (): void {
            $groups = app(Groups::class);
            $wholesale = $groups->create('卸', 'test');
            $groups->setPrice($this->variant($this->knit), $wholesale->id, 3000, 'test');
            $shop = $this->member('shop@example.com');
            $groups->join($shop->id, $wholesale->id, 'test');

            // ゲストと、グループに入っていない会員は定価
            $this->assertSame(4400, $this->card($this->knit)->price);
            $this->login($this->member('plain@example.com'));
            $this->assertSame(4400, $this->card($this->knit)->price);

            // グループの会員は、札・商品の画面・カートが卸価格
            $this->login($shop);
            $this->assertSame(3000, $this->card($this->knit)->price);
            $this->assertSame(3000, app(Catalog::class)->product($this->knit)?->card->price);
            $cart = $this->cart([$this->knit => 3]);
            $view = app(CartService::class)->view($cart);
            $this->assertSame(9000, $view->subtotal);
            $this->assertTrue($view->lines[0]['memberPriced']);

            // 注文の明細の単価も卸価格（納品書・決済代行は明細を読む）。効いた印のイベントには名前・メールを入れない
            $sale = $this->place($cart, 'shop@example.com');
            $item = $sale->lines()->where('line_type', 'item')->sole();
            $this->assertSame([3000, 9000], [(int) $item->unit_amount, (int) $item->amount]);
            $this->assertSame(9000 + 550, (int) $sale->total_amount);
            $event = DomainEvent::query()->where('type', 'order.group_price_applied')->sole();
            $this->assertSame($sale->id, $event->aggregate_id);
            $this->assertSame(['group' => $wholesale->mark(), 'lines' => [['position' => 1, 'variant_id' => $this->variant($this->knit)->id, 'list_amount' => 4400, 'unit_amount' => 3000]]], $event->payload);
            $this->assertStringNotContainsString('shop@example.com', json_encode($event->payload, JSON_THROW_ON_ERROR));
        });
    }

    public function test_no_discount_is_stacked_on_wholesale_lines_even_in_a_cart_mixed_with_list_price_items(): void
    {
        $this->inside('mga', function (): void {
            $groups = app(Groups::class);
            $wholesale = $groups->create('卸', 'test');
            $groups->setPrice($this->variant($this->knit), $wholesale->id, 3000, 'test');
            $shop = $this->member('shop@example.com');
            $groups->join($shop->id, $wholesale->id, 'test');
            $this->login($shop);
            $coupons = app(CouponService::class);
            $coupons->create(['method' => 'automatic', 'label' => '秋の 10%', 'name' => 'テスト', 'kind' => 'percent', 'value' => 10], 'test');

            // 卸価格だけのカート: 自動の割引は効かない。入れたクーポンも理由つきで断る
            $only = $this->cart([$this->knit => 2]);
            $this->assertSame(0, app(CartService::class)->view($only)->discount);
            $coupons->create(['code' => 'OFF500', 'name' => 'テスト', 'kind' => 'fixed', 'value' => 500], 'test');
            app(CartService::class)->applyCoupon($only, 'OFF500');
            $this->assertSame(0, app(CartService::class)->view($only)->discount);
            $this->assertSame(CouponService::MEMBER_PRICED, app(CartService::class)->view($only)->couponNotice);

            // 定価の商品と混ざったカート: 値引きは定価の明細だけ（マフラー 2 点 6,600 円の 10% = 660 円）
            $mixed = $this->cart([$this->knit => 2, $this->scarf => 2]);
            $view = app(CartService::class)->view($mixed);
            $this->assertSame(6000 + 6600, $view->subtotal);
            $this->assertSame(660, $view->discount);
            $sale = $this->place($mixed, 'shop@example.com');
            $this->assertSame(-660, (int) $sale->lines()->where('kind', 'discount')->sum('amount'));
            // 割り振りもマフラーの明細だけ（ニットの卸価格の明細には 1 円も配らない）
            $knitPosition = (int) $sale->lines()->where('variant_id', $this->variant($this->knit)->id)->value('position');
            $scarfPosition = (int) $sale->lines()->where('variant_id', $this->variant($this->scarf)->id)->value('position');
            $allocations = CouponRedemption::query()->where('transaction_id', $sale->id)->sole()->allocations;
            $this->assertSame([$scarfPosition => 660], array_map('intval', $allocations));
            $this->assertArrayNotHasKey($knitPosition, $allocations);
        });
    }

    public function test_the_discount_is_allocated_per_variant_when_one_product_has_wholesale_and_list_price_variants(): void
    {
        $this->inside('mga', function (): void {
            $listing = app(ListingService::class)->create(Seller::query()->firstOrFail(), 'product', ['title' => 'エプロン', 'unit_amount' => 4800, 'status' => ListingStatus::Active]);
            $listing = app(VariantService::class)->define($listing, $listing->version, [['name' => 'サイズ', 'values' => ['M', 'L']]]);
            $variants = $listing->variants()->get()->keyBy(static fn (ListingVariant $v): string => $v->label());

            foreach ($variants as $variant) {
                app(StockService::class)->receive($variant, Location::query()->firstOrFail(), 10);
            }

            $groups = app(Groups::class);
            $wholesale = $groups->create('卸', 'test');
            $groups->setPrice($variants['M'], $wholesale->id, 3200, 'test');
            $shop = $this->member('shop@example.com');
            $groups->join($shop->id, $wholesale->id, 'test');
            $this->login($shop);
            app(CouponService::class)->create(['method' => 'automatic', 'label' => '秋の 10%', 'name' => 'テスト', 'kind' => 'percent', 'value' => 10], 'test');
            $carts = app(CartService::class);
            [$cart] = $carts->create();
            $carts->add($cart, $variants['M']->id, 1);
            $carts->add($cart, $variants['L']->id, 1);

            // 同じ商品でも、値引きは定価の L（4,800 円の 10% = 480 円）だけに、割り振りも L の明細だけに
            $sale = $this->place($cart, 'shop@example.com');
            $positions = $sale->lines()->where('line_type', 'item')->pluck('position', 'variant_id');
            $this->assertSame([(int) $positions[$variants['L']->id] => 480], array_map('intval', CouponRedemption::query()->where('transaction_id', $sale->id)->sole()->allocations));
        });
    }

    public function test_a_partial_return_does_not_take_the_member_price_from_the_wholesale_line(): void
    {
        $this->inside('mga', function (): void {
            app(PluginStates::class)->set('member-ranks', true, 'test');
            $groups = app(Groups::class);
            $wholesale = $groups->create('卸', 'test');
            $groups->setPrice($this->variant($this->knit), $wholesale->id, 3000, 'test');
            $shop = $this->member('shop@example.com');
            $groups->join($shop->id, $wholesale->id, 'test');
            app(Ranks::class)->setManually($shop->id, 3, 'operator:boss');
            $this->login($shop);
            // ニット 2 点（卸 6,000 円）＋ マフラー 2 点（6,600 円。会員価格 5% の 330 円引き）
            $sale = $this->place($this->cart([$this->knit => 2, $this->scarf => 2]), 'shop@example.com');
            $this->assertSame(-330, (int) $sale->lines()->where('kind', 'discount')->sum('amount'));
            $this->pay($sale);
            $this->shipAll($sale);
            $sale = Transaction::query()->findOrFail($sale->id);
            $knit = (int) $sale->lines()->where('variant_id', $this->variant($this->knit)->id)->value('position');
            $scarf = (int) $sale->lines()->where('variant_id', $this->variant($this->scarf)->id)->value('position');

            // ニットを 1 点返す: 会員価格はマフラーにだけ効いたので、返すのは卸の単価 3,000 円ちょうど
            $plan = app(OrderReturns::class)->preview($sale, new ReturnRequest([$knit => ['quantity' => 1, 'restock' => false, 'addons' => true]], false, 0, ReturnReason::Returned, 'provider'));
            $this->assertSame(3000, $plan->total);
            // マフラーを 1 点返す: 3,300 円 − 会員価格の半分 165 円
            $plan = app(OrderReturns::class)->preview($sale, new ReturnRequest([$scarf => ['quantity' => 1, 'restock' => false, 'addons' => true]], false, 0, ReturnReason::Returned, 'provider'));
            $this->assertSame(3300 - 165, $plan->total);
        });
    }

    public function test_the_minimum_subtotal_of_a_discount_counts_only_lines_it_can_apply_to(): void
    {
        $this->inside('mga', function (): void {
            $groups = app(Groups::class);
            $wholesale = $groups->create('卸', 'test');
            $groups->setPrice($this->variant($this->knit), $wholesale->id, 3000, 'test');
            $shop = $this->member('shop@example.com');
            $groups->join($shop->id, $wholesale->id, 'test');
            $this->login($shop);
            // 5,000 円以上で 10%: ニット 2 点 6,000 円（卸）＋ マフラー 1 点 3,300 円 → 値引きを重ねられる行は 3,300 円なので届かない
            app(CouponService::class)->create(['method' => 'automatic', 'label' => '5千円以上', 'name' => 'テスト', 'kind' => 'percent', 'value' => 10, 'min_subtotal' => 5000], 'test');
            $this->assertSame(0, app(CartService::class)->view($this->cart([$this->knit => 2, $this->scarf => 1]))->discount);
            $this->assertSame(660, app(CartService::class)->view($this->cart([$this->knit => 2, $this->scarf => 2]))->discount);
        });
    }

    public function test_member_ranks_and_member_groups_work_in_the_same_shop_and_the_member_price_skips_wholesale_lines(): void
    {
        $this->inside('mga', function (): void {
            app(PluginStates::class)->set('member-ranks', true, 'test');
            $groups = app(Groups::class);
            $wholesale = $groups->create('卸', 'test');
            $groups->setPrice($this->variant($this->knit), $wholesale->id, 3000, 'test');
            $shop = $this->member('shop@example.com');
            $groups->join($shop->id, $wholesale->id, 'test');
            // ゴールド（5%）の会員価格は、定価のマフラーにだけ効く（6,600 円の 5% = 330 円）
            app(Ranks::class)->setManually($shop->id, 3, 'operator:boss');
            $this->login($shop);
            $view = app(CartService::class)->view($this->cart([$this->knit => 2, $this->scarf => 2]));
            $this->assertSame('member-price:rank3-5', $view->discountId);
            $this->assertSame(330, $view->discount);
        });
    }

    public function test_an_order_confirmed_with_the_wholesale_price_is_not_placed_after_the_member_leaves_or_moves_the_group(): void
    {
        $this->inside('mga', function (): void {
            $groups = app(Groups::class);
            $wholesale = $groups->create('卸', 'test');
            $corporate = $groups->create('法人', 'test');
            $groups->setPrice($this->variant($this->knit), $wholesale->id, 3000, 'test');
            $groups->setPrice($this->variant($this->knit), $corporate->id, 3000, 'test');
            $shop = $this->member('shop@example.com');
            $groups->join($shop->id, $wholesale->id, 'test');
            $this->login($shop);

            foreach ([fn () => $groups->leave($shop->id, 'test'), fn () => $groups->join($shop->id, $corporate->id, 'test')] as $change) {
                $groups->join($shop->id, $wholesale->id, 'test');
                app(MemberPricing::class)->forget();
                $cart = $this->cart([$this->knit => 1]);
                $input = $this->input('shop@example.com');
                $fingerprint = CheckoutSummary::fingerprintOf(app(CartService::class)->view($cart, $input->destination(), 'shop@example.com', $input->pointsRequested()));
                // 確かめの画面の後にグループから外された・同じ卸価格の別のグループへ移された: 錠の中で読み直すと指紋が合わない
                $change();

                try {
                    app(PlaceOrder::class)->place($cart, $input, $this->key(), $fingerprint);
                    $this->fail('確かめた後にグループが変わったのに注文できた');
                } catch (OrderException $e) {
                    $this->assertTrue($e->changed);
                }
            }

            $this->assertSame(0, Transaction::query()->count());
        });
    }

    public function test_group_only_products_are_hidden_from_others_and_from_everyone_when_the_app_is_stopped(): void
    {
        $this->inside('mga', function (): void {
            $groups = app(Groups::class);
            $wholesale = $groups->create('卸', 'test');
            $corporate = $groups->create('法人', 'test');
            $groups->setVisibility(Listing::query()->findOrFail($this->knit), $wholesale->id, 'test');
            $shop = $this->member('shop@example.com');
            $groups->join($shop->id, $wholesale->id, 'test');
            $other = $this->member('other@example.com');
            $groups->join($other->id, $corporate->id, 'test');

            // ゲスト・ほかのグループの会員には無い商品（商品の画面も、URL から直にカートへも）
            $this->assertNull(app(Catalog::class)->product($this->knit));
            $this->login($other);
            $this->assertNull(app(Catalog::class)->product($this->knit));
            $this->assertSame([], app(Catalog::class)->purchasableVariants([$this->variant($this->knit)->id]));

            // そのグループの会員には見える
            $this->login($shop);
            $this->assertNotNull(app(Catalog::class)->product($this->knit));

            // App を止めたら、決めた商品は誰にも見せない
            app(PluginStates::class)->set(self::APP, false, 'test');
            $this->assertNull(app(Catalog::class)->product($this->knit));
        });
    }

    public function test_the_card_shows_the_range_of_prices_the_viewer_pays(): void
    {
        $this->inside('mga', function (): void {
            $listing = app(ListingService::class)->create(Seller::query()->firstOrFail(), 'product', ['title' => 'エプロン', 'unit_amount' => 4800, 'status' => ListingStatus::Active]);
            $listing = app(VariantService::class)->define($listing, $listing->version, [['name' => 'サイズ', 'values' => ['M', 'L']]]);
            $m = $listing->variants()->get()->first(static fn (ListingVariant $v): bool => $v->label() === 'M');
            $groups = app(Groups::class);
            $wholesale = $groups->create('卸', 'test');
            $groups->setPrice($m, $wholesale->id, 3200, 'test');
            $shop = $this->member('shop@example.com');
            $groups->join($shop->id, $wholesale->id, 'test');

            // ゲストは 4,800 円（幅なし）、グループの会員は 3,200 円〜（M は卸価格、L は定価）
            $card = $this->card($listing->id);
            $this->assertSame([4800, false], [$card->price, $card->priceVaries]);
            $this->login($shop);
            app(MemberPricing::class)->forget();
            $card = $this->card($listing->id);
            $this->assertSame([3200, true], [$card->price, $card->priceVaries]);
        });
    }

    public function test_a_member_who_left_and_a_broken_app_fall_back_to_the_list_price(): void
    {
        $this->inside('mga', function (): void {
            $groups = app(Groups::class);
            $wholesale = $groups->create('卸', 'test');
            $groups->setPrice($this->variant($this->knit), $wholesale->id, 3000, 'test');
            $shop = $this->member('shop@example.com');
            $groups->join($shop->id, $wholesale->id, 'test');
            $this->login($shop);
            $this->assertSame(3000, $this->card($this->knit)->price);

            // 止められた会員（行は残っても特典は無い）
            CustomerAccount::query()->whereKey($shop->id)->update(['disabled_at' => now()]);
            app(MemberPricing::class)->forget();
            $this->assertSame(4400, $this->card($this->knit)->price);
            CustomerAccount::query()->whereKey($shop->id)->update(['disabled_at' => null]);

            // App が落ちた: 定価で見せ、前の卸価格で確かめた注文は確定しない
            app(MemberPricing::class)->forget();
            $cart = $this->cart([$this->knit => 1]);
            $input = $this->input('shop@example.com');
            $fingerprint = CheckoutSummary::fingerprintOf(app(CartService::class)->view($cart, $input->destination(), 'shop@example.com', $input->pointsRequested()));
            // 卸価格だけが読めない（グループと見せない商品は読める。見せない商品が読めない時は画面の誤りにする決まりなので）
            $real = app(Groups::class);
            $this->app->instance(Groups::class, new class($real)
            {
                public function __construct(private readonly Groups $real) {}

                /**
                 * @param  array<int, mixed>  $arguments
                 */
                public function __call(string $name, array $arguments): mixed
                {
                    return $name === 'prices' ? throw new RuntimeException('落ちた') : $this->real->{$name}(...$arguments);
                }
            });
            app(MemberPricing::class)->forget();
            $this->assertSame(4400, app(CartService::class)->view($cart)->subtotal);

            try {
                app(PlaceOrder::class)->place($cart, $input, $this->key(), $fingerprint);
                $this->fail('App が落ちたのに、卸価格で確かめた注文が確定した');
            } catch (OrderException $e) {
                $this->assertTrue($e->changed);
            }
        });
    }

    public function test_the_wholesale_price_and_the_group_are_checked_when_saved(): void
    {
        $this->inside('mga', function (): void {
            $groups = app(Groups::class);
            $wholesale = $groups->create('卸', 'test');

            foreach ([0, -1, Groups::MAX_AMOUNT + 1] as $amount) {
                try {
                    $groups->setPrice($this->variant($this->knit), $wholesale->id, $amount, 'test');
                    $this->fail("卸価格 {$amount} を受け付けた");
                } catch (ValidationException) {
                }
            }

            // 会員でない台帳は入れない・同じ名前のグループは作らない・会員の残るグループは消さない
            $guest = app(CustomerAccounts::class)->forEmail('guest@example.com', 'test');
            $this->expectValidation(fn () => $groups->join($guest->id, $wholesale->id, 'test'));
            $this->expectValidation(fn () => $groups->create('卸', 'test'));
            $groups->join($this->member('shop@example.com')->id, $wholesale->id, 'test');
            $this->expectValidation(fn () => $groups->delete($wholesale->id, 'test'));

            // 外す: 卸価格を null にすると定価に戻る
            $groups->setPrice($this->variant($this->knit), $wholesale->id, 3000, 'test');
            $groups->setPrice($this->variant($this->knit), $wholesale->id, null, 'test');
            $this->assertSame([], $groups->prices($wholesale->id, [$this->variant($this->knit)->id]));
            $this->assertSame(2, DomainEvent::query()->where('type', 'member_group.price_set')->count());
        });
    }

    // --- 補助 ---

    /**
     * @return array{0: string, 1: string}
     */
    private function prepare(): array
    {
        app(PaymentGatewayService::class)->configureStripe(['secret_key' => implode('_', ['sk', 'test', 'FakeForTestsOnly0001234']), 'webhook_secret' => implode('_', ['whsec', 'FakeForTestsOnly0001234'])]);
        app(ShopSettingsService::class)->setShipping(['fee' => 550, 'free_over' => 100000]);
        app(PluginStates::class)->set(self::APP, true, 'test');
        $ids = [];

        foreach ([['ニット', 4400], ['マフラー', 3300]] as [$title, $amount]) {
            $listing = Listing::create(['seller_id' => Seller::query()->value('id'), 'kind' => 'product', 'title' => $title, 'unit_amount' => $amount, 'status' => 'active']);
            app(StockService::class)->receive($listing, Location::query()->firstOrFail(), 200);
            $ids[] = $listing->id;
        }

        return [$ids[0], $ids[1]];
    }

    private function expectValidation(\Closure $call): void
    {
        try {
            $call();
            $this->fail('確かめずに受け付けた');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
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

    private function login(CustomerAccount $account): void
    {
        Auth::guard('customer')->setUser(new Member($account, 'mga'));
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

    private function pay(Transaction $sale): void
    {
        app(PaymentService::class)->startCheckout($sale, 'x', 'y');
        $ref = PaymentAttempt::query()->where('transaction_id', $sale->id)->sole()->provider_ref;
        $this->assertSame('paid', app(PaymentNotices::class)->confirmPaid('stripe', 'evt_'.$sale->id, 'checkout.session.completed', $ref, $sale->id, (int) $sale->total_amount, 'jpy', 'pi_'.$sale->id));
    }

    private function shipAll(Transaction $sale): void
    {
        foreach (Fulfillment::query()->where('transaction_id', $sale->id)->get() as $fulfillment) {
            app(SaleOrderService::class)->ship(Transaction::query()->findOrFail($sale->id), $fulfillment->id, 'yamato', '1234', 'operator:test');
        }
    }

    private function place(Cart $cart, string $email): Transaction
    {
        $input = $this->input($email);
        $fingerprint = CheckoutSummary::fingerprintOf(app(CartService::class)->view($cart, $input->destination(), $email, $input->pointsRequested()));

        return app(PlaceOrder::class)->place($cart, $input, $this->key(), $fingerprint);
    }
}
