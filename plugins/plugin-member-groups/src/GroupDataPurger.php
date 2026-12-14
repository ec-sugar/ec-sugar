<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups;

use App\Core\Listing\Enums\ListingStatus;
use App\Core\Listing\Models\Listing;
use App\Core\Plugin\Contracts\PluginDataPurger;
use App\Core\Plugin\Services\PluginSettings;
use EcSugar\PluginMemberGroups\Models\Group;
use EcSugar\PluginMemberGroups\Models\GroupApplication;
use EcSugar\PluginMemberGroups\Models\GroupListing;
use EcSugar\PluginMemberGroups\Models\GroupMember;
use EcSugar\PluginMemberGroups\Models\GroupPrice;
use EcSugar\PluginMemberGroups\Models\PriceImport;
use EcSugar\PluginMemberGroups\Models\PriceImportLine;

/**
 * 止めた店で、オーナーが「この App のデータを消す」を選んだ時に呼ばれる（ADR 0092）。消すのは自分の表の行だけ（子の表から）。
 * App を止めた時点で卸価格は効かず、グループだけの商品は誰にも見えない（ADR 0114）。行を消すと、グループだけの商品が**誰にでも見える**ふつうの商品に戻るので、
 * 公開中のグループだけの商品が残る間は断る（卸の商品を、消すだけで誰にでも見せない）。法人・卸のお申し込み（会社名などの個人情報）も消す。
 * 商品そのもの（核の listings）と会員の台帳は消さない。ファイルは持たない
 */
final class GroupDataPurger implements PluginDataPurger
{
    public function refusal(): ?string
    {
        // 卸の店（ADR 0114）のまま消すと、設定の行も消えて、どなたにも価格を表示し販売する店に戻る。止めた間はどなたにも価格を見せない側に倒しているので、先に設定を切ってもらう
        if ((app(PluginSettings::class)->publicValues(MemberGroupsServiceProvider::PLUGIN)['wholesale_only'] ?? false) === true) {
            return '「卸の店にする」がオンのままです。データを削除すると、どなたにも価格が表示され、ご注文いただけるようになります。'
                .'先に App の設定で「卸の店にする」をオフにしてから削除してください。';
        }

        $active = Listing::query()->whereIn('id', GroupListing::query()->select('listing_id'))->where('status', ListingStatus::Active->value)->count();

        return $active === 0 ? null
            : "グループの会員だけに表示する公開中の商品が {$active} 点あります。データを削除すると、この商品がどなたにも表示されます。"
                .'先に商品を下書きか終了にするか、App を使う状態に戻して商品の「会員グループ」の欄で表示する相手を変えてから削除してください。';
    }

    public function purgeRows(): array
    {
        return [
            'member_groups_applications' => GroupApplication::query()->delete(),
            'member_groups_import_lines' => PriceImportLine::query()->delete(),
            'member_groups_imports' => PriceImport::query()->delete(),
            'member_groups_prices' => GroupPrice::query()->delete(),
            'member_groups_listings' => GroupListing::query()->delete(),
            'member_groups_members' => GroupMember::query()->delete(),
            'member_groups_groups' => Group::query()->delete(),
        ];
    }

    public function purgeFiles(): int
    {
        return 0;
    }
}
