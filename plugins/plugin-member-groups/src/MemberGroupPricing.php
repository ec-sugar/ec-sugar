<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups;

use App\Core\Plugin\Contracts\MemberPriceGate;
use App\Core\Plugin\Contracts\MemberPricingHandler;
use App\Core\Plugin\MemberGroup;
use App\Core\Plugin\Services\PluginSettings;

/**
 * 核の会員の値段の口（ADR 0114）の実装。グループの会員に、そのグループの卸価格を種類の単価として渡し、グループだけの商品をほかの人に見せない。
 * 店まるごと卸の店（設定の wholesale_only）では、グループの会員でない人に値段を見せず、売らない（MemberPriceGate）
 */
final class MemberGroupPricing implements MemberPriceGate, MemberPricingHandler
{
    public function groupOf(string $customerAccountId): ?MemberGroup
    {
        $group = app(Groups::class)->groupOf($customerAccountId);

        return $group === null ? null : new MemberGroup($group->mark(), $group->name);
    }

    public function variantPrices(string $customerAccountId, array $variantIds): array
    {
        $group = app(Groups::class)->groupOf($customerAccountId);

        return $group === null ? [] : app(Groups::class)->prices($group->id, $variantIds);
    }

    public function hiddenListings(?string $customerAccountId, bool $enabled): array
    {
        $group = $enabled && $customerAccountId !== null ? app(Groups::class)->groupOf($customerAccountId) : null;

        return app(Groups::class)->hiddenFrom($group?->id, $enabled);
    }

    public function pricesHidden(?string $customerAccountId, bool $enabled): bool
    {
        if ((self::settings()['wholesale_only'] ?? false) !== true) {
            return false;
        }

        // 卸の店のまま App を止めた店は、どなたにも値段を見せない（グループが読めないので、会員かを決められない）
        if (! $enabled || $customerAccountId === null) {
            return true;
        }

        return app(Groups::class)->groupOf($customerAccountId) === null;
    }

    public function priceNotice(): string
    {
        $notice = self::settings()['price_notice'] ?? '';

        return is_string($notice) ? $notice : '';
    }

    /**
     * @return array<string, mixed>
     */
    private static function settings(): array
    {
        return app(PluginSettings::class)->publicValues(MemberGroupsServiceProvider::PLUGIN) ?? [];
    }
}
