<?php

declare(strict_types=1);

namespace App\Admin\Services;

use App\Core\Catalog\Models\Category;
use App\Core\Listing\Enums\ListingStatus;
use App\Core\Listing\Enums\OfferSide;
use App\Core\Listing\Enums\Pricing;
use App\Core\Listing\Models\Listing;
use App\Core\Plugin\PluginRegistry;
use App\Core\Plugin\Services\PluginStates;
use App\Core\Section\Models\ShopPage;
use App\Core\Shop\Services\ShopSettingsService;
use Illuminate\Database\Eloquent\Builder;

/**
 * セクションのリンクの欄で選べる行き先（店の文脈の中だけ）。保存する値は今のリンクの決まり（店の中のパスか https の URL。
 * SectionValues::safeLink）のままで、ここは選ぶための候補と名前を返すだけ（何も書かない）。
 *
 * - ショップのページ: トップ・すべての商品・ご注文の確認・特商法の表記・プライバシーポリシー（本文があるときだけ）
 * - カテゴリ: 階層の順に、名前と深さ（CATEGORY_LIMIT 件まで）
 * - 自由なページ: ゴミ箱のものを除き、並び順に。公開中か下書きか
 * - App の入口: この店で使っている App が宣言した入口（PluginDefinition の shopLinks）だけ。使っていない App の入口は出さない
 * - 商品: 件数が多いので、名前で探したときだけ（PRODUCT_LIMIT 件まで。LIKE の記号は文字として扱う）。売る側の固定価格の商品で、
 *   探すときは販売を終えたものを除く。打ったパス（/products/{ID}）の名前を引くときは、終えたものも状態つきで返す
 *
 * 名前は店の人が入れた文字のまま返す（エスケープは描く側。管理画面は Vue の文字の差し込みだけで描く）
 */
final class LinkTargets
{
    public const int CATEGORY_LIMIT = 300;

    public const int PRODUCT_LIMIT = 20;

    public const int QUERY_MAX = 100;

    private const string PRODUCT_PATH = '#\A/products/([0-9A-Za-z]{26})\z#';

    public function __construct(
        private readonly PluginRegistry $plugins,
        private readonly PluginStates $states,
        private readonly ShopSettingsService $settings,
    ) {}

    /**
     * @return array{
     *     targets: list<array{kind: string, label: string, path: string, depth?: int, status?: string, app?: string}>,
     *     products: list<array{kind: string, label: string, path: string, status: string}>,
     *     more: array{categories: bool, products: bool},
     *     limits: array{products: int, query: int}
     * }
     */
    public function all(?string $query, ?string $path): array
    {
        [$categories, $moreCategories] = $this->categories();
        [$products, $moreProducts] = $this->products($query, $path);

        return [
            'targets' => [...$this->shopPages(), ...$categories, ...$this->freePages(), ...$this->appLinks()],
            'products' => $products,
            'more' => ['categories' => $moreCategories, 'products' => $moreProducts],
            'limits' => ['products' => self::PRODUCT_LIMIT, 'query' => self::QUERY_MAX],
        ];
    }

    /**
     * @return list<array{kind: string, label: string, path: string}>
     */
    private function shopPages(): array
    {
        $pages = [
            ['kind' => 'shop', 'label' => 'トップ', 'path' => '/'],
            ['kind' => 'shop', 'label' => 'すべての商品', 'path' => '/products'],
            ['kind' => 'shop', 'label' => 'ご注文の確認', 'path' => '/orders'],
            ['kind' => 'shop', 'label' => '特定商取引法に基づく表記', 'path' => '/legal/commerce'],
        ];

        if ($this->settings->hasPrivacyPolicy()) {
            $pages[] = ['kind' => 'shop', 'label' => 'プライバシーポリシー', 'path' => '/privacy'];
        }

        return $pages;
    }

    /**
     * 階層の順（親の後に子。同じ親の中は並び順）。深さは 0 から
     *
     * @return array{0: list<array{kind: string, label: string, path: string, depth: int}>, 1: bool}
     */
    private function categories(): array
    {
        $rows = Category::query()->orderBy('position')->orderBy('id')->limit(self::CATEGORY_LIMIT + 1)->get(['id', 'parent_id', 'name', 'slug']);
        $more = $rows->count() > self::CATEGORY_LIMIT;
        $rows = $rows->take(self::CATEGORY_LIMIT);
        $children = $rows->groupBy(static fn (Category $c): string => $c->parent_id ?? '');
        $ids = $rows->pluck('id')->flip();
        $out = [];

        $walk = static function (string $parent, int $depth) use (&$walk, &$out, $children): void {
            foreach ($children->get($parent) ?? [] as $category) {
                $out[] = ['kind' => 'category', 'label' => $category->name, 'path' => '/categories/'.$category->slug, 'depth' => $depth];

                if ($depth < Category::MAX_DEPTH) {
                    $walk($category->id, $depth + 1);
                }
            }
        };

        $walk('', 0);

        // 上限で親が切れた子も落とさない（親の無いものとして最後に）
        foreach ($rows as $category) {
            if ($category->parent_id !== null && ! $ids->has($category->parent_id)) {
                $out[] = ['kind' => 'category', 'label' => $category->name, 'path' => '/categories/'.$category->slug, 'depth' => 0];
            }
        }

        return [$out, $more];
    }

    /**
     * @return list<array{kind: string, label: string, path: string, status: string}>
     */
    private function freePages(): array
    {
        return ShopPage::query()->orderBy('position')->orderBy('id')->limit(ShopPage::MAX_PAGES)->get(['slug', 'title', 'status'])
            ->map(static fn (ShopPage $page): array => [
                'kind' => 'page',
                'label' => $page->title,
                'path' => '/pages/'.$page->slug,
                'status' => $page->isPublished() ? 'published' : 'draft',
            ])->values()->all();
    }

    /**
     * @return list<array{kind: string, label: string, path: string, app: string}>
     */
    private function appLinks(): array
    {
        $out = [];

        foreach ($this->plugins->all() as $plugin) {
            if ($plugin->shopLinks === [] || ! $this->states->enabled($plugin->name)) {
                continue;
            }

            foreach ($plugin->shopLinks as $link) {
                $out[] = ['kind' => 'app', 'label' => $link->label, 'path' => $link->path, 'app' => $plugin->title];
            }
        }

        return $out;
    }

    /**
     * @return array{0: list<array{kind: string, label: string, path: string, status: string}>, 1: bool}
     */
    private function products(?string $query, ?string $path): array
    {
        $found = [];
        $more = false;

        if ($query !== null && $query !== '') {
            $rows = $this->sold()->where('status', '!=', ListingStatus::Archived)
                ->whereRaw('title ILIKE ?', ['%'.addcslashes($query, '\\%_').'%'])
                ->orderByDesc('updated_at')->orderBy('id')
                ->limit(self::PRODUCT_LIMIT + 1)->get(['id', 'title', 'status']);
            $more = $rows->count() > self::PRODUCT_LIMIT;
            $found = $rows->take(self::PRODUCT_LIMIT)->all();
        }

        if ($path !== null && preg_match(self::PRODUCT_PATH, $path, $m) === 1) {
            $id = strtolower($m[1]);

            if (! in_array($id, array_map(static fn (Listing $l): string => $l->id, $found), true)) {
                $one = $this->sold()->whereKey($id)->first(['id', 'title', 'status']);

                if ($one !== null) {
                    $found[] = $one;
                }
            }
        }

        return [array_map(static fn (Listing $listing): array => [
            'kind' => 'product',
            'label' => $listing->title,
            'path' => '/products/'.$listing->id,
            'status' => $listing->status->value,
        ], array_values($found)), $more];
    }

    /**
     * ショップの商品の画面に出せる種類（売る側の固定価格。ほかは /products/{ID} が開かない）
     *
     * @return Builder<Listing>
     */
    private function sold(): Builder
    {
        return Listing::query()->where('offer_side', OfferSide::Sell)->where('pricing', Pricing::Fixed);
    }
}
