<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Services\LinkTargets;
use App\Admin\Services\OperatorAccess;
use App\Core\Catalog\Models\Category;
use App\Core\Listing\Enums\ListingStatus;
use App\Core\Listing\Enums\OfferSide;
use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\Seller;
use App\Core\Plugin\Contracts\ShopPagesProvider;
use App\Core\Plugin\PluginDefinition;
use App\Core\Plugin\PluginRegistry;
use App\Core\Plugin\Services\PluginStates;
use App\Core\Plugin\ShopLink;
use App\Core\Section\Models\ShopPage;
use App\Core\Shop\Services\ShopSettingsService;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use InvalidArgumentException;
use Tests\Support\OperatorSession;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * セクションのリンクの欄の行き先の候補（GET /api/tenants/{店}/link-targets）:
 * ショップのページ・カテゴリ（階層の順）・自由なページ（下書きの印）・使っている App の入口だけ・名前で探した商品（LIKE の記号は文字・上限）。
 * ほかの店の行は出ない。読むのは閲覧の段階から、任されていない店は 404。App の入口の宣言の決まり
 */
final class LinkTargetsTest extends TestCase
{
    use DatabaseTruncation;
    use OperatorSession;
    use WithTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureAdminHost();
    }

    protected function tearDown(): void
    {
        $this->deleteTenants();

        parent::tearDown();
    }

    public function test_it_lists_shop_pages_categories_free_pages_and_only_the_entrances_of_apps_in_use(): void
    {
        $this->enrolledOperator();
        $this->tenant('lta');
        app(PluginRegistry::class)->register(new PluginDefinition(
            name: 'links-sample', title: '入口の見本', description: '', pluginApi: PluginRegistry::API_VERSION,
            shopLinks: [new ShopLink('links-sample', 'フォーム', '/p/links-sample'), new ShopLink('links-sample', '一覧', '/p/links-sample/list')],
        ));
        $this->inside('lta', function (): void {
            $coffee = Category::create(['name' => 'コーヒー', 'slug' => 'coffee', 'position' => 1]);
            Category::create(['name' => '豆', 'slug' => 'beans', 'position' => 1, 'parent_id' => $coffee->id]);
            Category::create(['name' => 'お茶', 'slug' => 'tea', 'position' => 2]);
            ShopPage::create(['slug' => 'about', 'title' => '私たちについて', 'in_nav' => true, 'position' => 1, 'status' => ShopPage::PUBLISHED]);
            ShopPage::create(['slug' => 'soon', 'title' => '準備中のページ', 'in_nav' => false, 'position' => 2, 'status' => ShopPage::DRAFT]);
            ShopPage::create(['slug' => 'old', 'title' => 'ゴミ箱のページ', 'in_nav' => false, 'position' => 3, 'status' => ShopPage::PUBLISHED])->delete();
        });

        // 使っていない App の入口は出ない。プライバシーポリシーは本文が無ければ出ない。商品は探すまで返さない
        $targets = $this->send('GET', '/api/tenants/lta/link-targets')->assertOk()
            ->assertJsonPath('products', [])
            ->assertJsonPath('limits.products', LinkTargets::PRODUCT_LIMIT)
            ->json('targets');
        $this->assertSame([
            ['kind' => 'shop', 'label' => 'トップ', 'path' => '/'],
            ['kind' => 'shop', 'label' => 'すべての商品', 'path' => '/products'],
            ['kind' => 'shop', 'label' => 'ご注文の確認', 'path' => '/orders'],
            ['kind' => 'shop', 'label' => '特定商取引法に基づく表記', 'path' => '/legal/commerce'],
            ['kind' => 'category', 'label' => 'コーヒー', 'path' => '/categories/coffee', 'depth' => 0],
            ['kind' => 'category', 'label' => '豆', 'path' => '/categories/beans', 'depth' => 1],
            ['kind' => 'category', 'label' => 'お茶', 'path' => '/categories/tea', 'depth' => 0],
            ['kind' => 'page', 'label' => '私たちについて', 'path' => '/pages/about', 'status' => 'published'],
            ['kind' => 'page', 'label' => '準備中のページ', 'path' => '/pages/soon', 'status' => 'draft'],
        ], $targets);

        // 使うと入口が並ぶ（App の名前つき）。本文を入れるとプライバシーポリシーも
        $this->inside('lta', function (): void {
            app(PluginStates::class)->set('links-sample', true, 'test');
            app(ShopSettingsService::class)->setPrivacyPolicy(['body' => '個人情報の扱い'], 'test');
        });
        $targets = $this->send('GET', '/api/tenants/lta/link-targets')->assertOk()->json('targets');
        $this->assertContains(['kind' => 'shop', 'label' => 'プライバシーポリシー', 'path' => '/privacy'], $targets);
        $this->assertSame([
            ['kind' => 'app', 'label' => 'フォーム', 'path' => '/p/links-sample', 'app' => '入口の見本'],
            ['kind' => 'app', 'label' => '一覧', 'path' => '/p/links-sample/list', 'app' => '入口の見本'],
        ], array_values(array_filter($targets, static fn (array $t): bool => $t['kind'] === 'app' && str_starts_with($t['path'], '/p/links-sample'))));

        // 止めるとまた消える
        $this->inside('lta', fn () => app(PluginStates::class)->set('links-sample', false, 'test'));
        $this->assertSame([], $this->apps($this->send('GET', '/api/tenants/lta/link-targets')->assertOk()->json('targets'), '/p/links-sample'));
    }

    public function test_the_official_apps_declare_their_entrances(): void
    {
        $this->requiresApps('contact');
        $this->enrolledOperator();
        $this->tenant('ltc');
        $this->assertSame([], $this->apps($this->send('GET', '/api/tenants/ltc/link-targets')->assertOk()->json('targets'), '/p/contact'));

        $this->inside('ltc', fn () => app(PluginStates::class)->set('contact', true, 'test'));
        $this->assertSame([['kind' => 'app', 'label' => 'お問い合わせ', 'path' => '/p/contact', 'app' => 'お問い合わせ']],
            $this->apps($this->send('GET', '/api/tenants/ltc/link-targets')->assertOk()->json('targets'), '/p/contact'));
    }

    public function test_products_are_searched_by_name_with_like_signs_as_letters_and_capped(): void
    {
        $this->enrolledOperator();
        $this->tenant('ltp');
        $ids = $this->inside('ltp', function (): array {
            for ($i = 1; $i <= LinkTargets::PRODUCT_LIMIT + 3; $i++) {
                $this->product("ブレンド {$i}");
            }

            return [
                'percent' => $this->product('100% 果汁'),
                'underscore' => $this->product('a_b の皿'),
                'plain' => $this->product('ab の皿'),
                'draft' => $this->product('下書きの豆', ListingStatus::Draft),
                'archived' => $this->product('終えた豆', ListingStatus::Archived),
                'buy' => $this->product('買取の豆', side: OfferSide::Buy),
            ];
        });

        // 件数の上限（越えたら more）。新しく直した順
        $many = $this->send('GET', '/api/tenants/ltp/link-targets?q='.rawurlencode('ブレンド'))->assertOk()
            ->assertJsonCount(LinkTargets::PRODUCT_LIMIT, 'products')
            ->assertJsonPath('more.products', true)
            ->assertJsonPath('products.0.kind', 'product');
        $this->assertStringStartsWith('/products/', (string) $many->json('products.0.path'));

        // LIKE の記号は文字として扱う（% や _ で全部に当たらない）
        $this->send('GET', '/api/tenants/ltp/link-targets?q='.rawurlencode('%'))->assertOk()
            ->assertJsonPath('products', [['kind' => 'product', 'label' => '100% 果汁', 'path' => '/products/'.$ids['percent'], 'status' => 'active']])
            ->assertJsonPath('more.products', false);
        $this->send('GET', '/api/tenants/ltp/link-targets?q='.rawurlencode('a_b'))->assertOk()
            ->assertJsonCount(1, 'products')->assertJsonPath('products.0.path', '/products/'.$ids['underscore']);

        // 下書きは印つきで出る。販売を終えたもの・ショップの商品の画面に出ない種類は探しても出ない
        $beans = $this->send('GET', '/api/tenants/ltp/link-targets?q='.rawurlencode('豆'))->assertOk()->json('products');
        $this->assertSame([['kind' => 'product', 'label' => '下書きの豆', 'path' => '/products/'.$ids['draft'], 'status' => 'draft']], $beans);

        // 打ったパスの名前は、終えた商品も状態つきで返す（大文字の ID も同じ商品）
        $this->send('GET', '/api/tenants/ltp/link-targets?path='.rawurlencode('/products/'.strtoupper($ids['archived'])))->assertOk()
            ->assertJsonPath('products', [['kind' => 'product', 'label' => '終えた豆', 'path' => '/products/'.$ids['archived'], 'status' => 'archived']]);
        $this->send('GET', '/api/tenants/ltp/link-targets?path='.rawurlencode('/products/'.$ids['buy']))->assertOk()->assertJsonPath('products', []);

        // 長すぎる言葉は 422
        $this->send('GET', '/api/tenants/ltp/link-targets?q='.str_repeat('あ', LinkTargets::QUERY_MAX + 1))->assertStatus(422)->assertJsonValidationErrors('q');
    }

    public function test_rows_of_other_shops_do_not_show(): void
    {
        $this->enrolledOperator();
        $this->tenant('ltx');
        $this->tenant('lty');
        $other = $this->inside('lty', function (): string {
            Category::create(['name' => '隣の店のカテゴリ', 'slug' => 'next-door', 'position' => 1]);
            ShopPage::create(['slug' => 'next-door', 'title' => '隣の店のページ', 'in_nav' => true, 'position' => 1, 'status' => ShopPage::PUBLISHED]);

            return $this->product('隣の店の豆');
        });

        $response = $this->send('GET', '/api/tenants/ltx/link-targets?q='.rawurlencode('隣').'&path='.rawurlencode("/products/{$other}"))->assertOk()
            ->assertJsonPath('products', []);
        $this->assertSame(['shop'], array_values(array_unique(array_column($response->json('targets'), 'kind'))));

        // 自分の店からは見える（同じ要求の形で確かめる）
        $this->assertSame('隣の店の豆', $this->send('GET', '/api/tenants/lty/link-targets?q='.rawurlencode('隣'))->assertOk()->json('products.0.label'));
    }

    public function test_reading_needs_a_signed_in_operator_with_the_shop(): void
    {
        $this->tenant('ltr');
        $this->tenant('lts');
        $this->send('GET', '/api/tenants/ltr/link-targets')->assertUnauthorized();

        [$reader] = $this->enrolledOperator('reader@example.com', 'staff');
        app(OperatorAccess::class)->grant($reader, 'ltr', 'read', 'test');
        $this->send('GET', '/api/tenants/ltr/link-targets')->assertOk()->assertJsonPath('targets.0.path', '/');
        // 任されていない店は無いのと同じ
        $this->send('GET', '/api/tenants/lts/link-targets')->assertNotFound();
    }

    public function test_an_app_declares_entrances_only_under_its_own_paths(): void
    {
        $refused = static function (Closure $make): ?string {
            try {
                $make();
            } catch (InvalidArgumentException $e) {
                return $e->getMessage();
            }

            return null;
        };

        // 形: ほかの App の道・核の道に見える頭でも、/p/ の下のほかの名前は断る。文字は 1〜20 字の 1 行
        $this->assertNotNull($refused(fn () => new ShopLink('mine', '入口', '/p/other')));
        $this->assertNotNull($refused(fn () => new ShopLink('mine', '入口', '/p/mine-two')));
        $this->assertNotNull($refused(fn () => new ShopLink('mine', '入口', '/p/mine/../x')));
        $this->assertNotNull($refused(fn () => new ShopLink('mine', '入口', 'https://example.com/')));
        $this->assertNotNull($refused(fn () => new ShopLink('mine', str_repeat('長', ShopLink::LABEL_MAX + 1), '/p/mine')));
        $this->assertNotNull($refused(fn () => new ShopLink('mine', "改行\nあり", '/p/mine')));
        $this->assertNull($refused(fn () => new ShopLink('mine', '入口', '/p/mine/list')));

        // 登録簿: /p/ でない入口は自分の検索に載せるページの頭の下だけ。3 個まで。同じ行き先は 2 つ置かない。名前は自分
        $registry = new PluginRegistry;
        $define = static fn (string $name, array $links, ?ShopPagesProvider $pages = null): PluginDefinition => new PluginDefinition(
            name: $name, title: $name, description: '', pluginApi: PluginRegistry::API_VERSION, shopPages: $pages, shopLinks: $links,
        );
        $this->assertStringContainsString('頭の下だけ', (string) $refused(fn () => $registry->register($define('aaa', [new ShopLink('aaa', '入口', '/products')]))));
        $this->assertStringContainsString('3 個まで', (string) $refused(fn () => $registry->register($define('bbb', [
            new ShopLink('bbb', '1', '/p/bbb/a'), new ShopLink('bbb', '2', '/p/bbb/b'), new ShopLink('bbb', '3', '/p/bbb/c'), new ShopLink('bbb', '4', '/p/bbb/d'),
        ]))));
        $this->assertStringContainsString('2 つあります', (string) $refused(fn () => $registry->register($define('ccc', [new ShopLink('ccc', '1', '/p/ccc'), new ShopLink('ccc', '2', '/p/ccc')]))));
        $this->assertStringContainsString('自分の名前', (string) $refused(fn () => $registry->register($define('ddd', [new ShopLink('eee', '1', '/p/eee')]))));
        $this->assertNull($refused(fn () => $registry->register($define('fff', [new ShopLink('fff', 'お知らせ', '/fff-news'), new ShopLink('fff', '一覧', '/fff-news/all')], new class implements ShopPagesProvider
        {
            public function prefix(): string
            {
                return 'fff-news';
            }

            public function routes(): void {}

            public function sitemap(int $limit): array
            {
                return [];
            }
        }))));
    }

    /**
     * @param  list<array<string, mixed>>  $targets
     * @return list<array<string, mixed>>
     */
    private function apps(array $targets, string $prefix): array
    {
        return array_values(array_filter($targets, static fn (array $t): bool => $t['kind'] === 'app' && str_starts_with((string) $t['path'], $prefix)));
    }

    private function product(string $title, ListingStatus $status = ListingStatus::Active, OfferSide $side = OfferSide::Sell): string
    {
        return Listing::create(['seller_id' => Seller::query()->value('id'), 'kind' => 'product', 'title' => $title, 'unit_amount' => 1000, 'status' => $status, 'offer_side' => $side])->id;
    }
}
