<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups;

use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\ListingOptionValue;
use App\Core\Listing\Models\ListingVariant;
use Illuminate\Support\Collection;

/**
 * 卸価格を入れる種類の並び（商品の画面の欄と CSV の書き出し）。種類の名前（「赤 / M」）は軸の値をまとめて 1 回で引く
 * （ListingVariant::label() を種類ごとに呼ぶと、種類の数だけ読みが増えるため）。消した種類は入れない（販売を止めた種類は入れる。また売れるため）
 */
final class VariantRows
{
    /**
     * @param  Collection<int, Listing>  $listings
     * @return list<array{listing: Listing, variant: ListingVariant, label: string, price: ?int}> 商品の並びのまま、種類は位置の順
     */
    public static function of(Collection $listings): array
    {
        if ($listings->isEmpty()) {
            return [];
        }

        $all = ListingVariant::query()->whereIn('listing_id', $listings->pluck('id')->all())->orderBy('position')->orderBy('id')->get();
        $labels = self::labels($all->all());
        $variants = $all->groupBy('listing_id');
        $rows = [];

        foreach ($listings as $listing) {
            foreach ($variants->get($listing->id, collect()) as $variant) {
                $rows[] = ['listing' => $listing, 'variant' => $variant, 'label' => $labels[$variant->id] ?? '', 'price' => $variant->price($listing)];
            }
        }

        return $rows;
    }

    /**
     * 種類の名前（種類の ID => 「赤 / M」。軸の無い種類は空の文字）
     *
     * @param  list<ListingVariant>  $variants
     * @return array<string, string>
     */
    public static function labels(array $variants): array
    {
        $valueIds = [];

        foreach ($variants as $variant) {
            foreach ($variant->valueIds() as $id) {
                $valueIds[$id] = true;
            }
        }

        $valueIds = array_keys($valueIds);
        $names = $valueIds === [] ? collect() : ListingOptionValue::query()->whereIn('id', $valueIds)->pluck('label', 'id');
        $out = [];

        foreach ($variants as $variant) {
            $out[$variant->id] = implode(' / ', array_map(static fn (string $id): string => (string) ($names[$id] ?? ''), $variant->valueIds()));
        }

        return $out;
    }
}
