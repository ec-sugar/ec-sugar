<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups;

use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\ListingVariant;
use App\Core\Money\Money;
use App\Core\Plugin\Contracts\ListingPanelFieldsFor;
use App\Core\Plugin\Contracts\ListingPanelHandler;
use App\Core\Plugin\Manifest\AppManifest;
use App\Core\Plugin\Manifest\SettingSpec;
use App\Core\Plugin\Manifest\SettingType;
use EcSugar\PluginMemberGroups\Models\Group;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 管理画面の商品の画面の「会員グループ」の欄（ADR 0050 の口。ADR 0114）:
 * ① この商品を表示する相手（すべての人・あるグループの会員だけ）② 種類 × グループの卸価格（文の欄。空なら卸価格なし）。
 * 欄は商品ごとに決める（核の ListingPanelFieldsFor。表示と保存の確かめが同じ欄）。卸価格の欄の名前は種類とグループの ID から作り、
 * 種類やグループの並びが変わっても同じ欄が同じ名前になる（p_<種類の ID の末尾 12 文字>_<グループの ID の末尾 8 文字>）。
 * 種類 × グループが PRICE_FIELDS を越える商品・値段が見積もりで決まる商品は、表示する相手の欄だけにして案内を出す（卸価格は CSV で）。
 * 書くのは Groups（連鎖のロック → 行のロック → イベント）。表示する相手と卸価格は 1 つのトランザクションで（どれかが断られたら全部を書かない）
 */
final class GroupListingPanel implements ListingPanelFieldsFor, ListingPanelHandler
{
    public const string EVERYONE = 'everyone';

    /** 卸価格の欄の数の上限（表示する相手の欄と合わせて核の上限 AppManifest::MAX_SETTINGS） */
    public const int PRICE_FIELDS = AppManifest::MAX_SETTINGS - 1;

    /** 卸価格の欄の形（1〜8 桁の数字。額の範囲は Groups::setPrice が確かめる） */
    private const string AMOUNT = '[0-9]{1,8}';

    /**
     * 商品に依らない欄（核は fieldsFor を聞くので、ふつうは使わない）。表示する相手だけ
     *
     * @return list<SettingSpec>
     */
    public function fields(): array
    {
        return [self::visibilityField(app(Groups::class)->all())];
    }

    /**
     * @return list<SettingSpec>
     */
    public function fieldsFor(Listing $listing): array
    {
        $groups = app(Groups::class)->all();
        $fields = [self::visibilityField($groups)];

        foreach (self::cells($listing, $groups) ?? [] as $key => $cell) {
            $name = mb_substr($cell['group']->name, 0, 40);
            $label = $cell['label'] === '' ? "{$name} の卸価格（円）" : mb_substr($cell['label'], 0, 40)."・{$name} の卸価格（円）";
            $fields[] = new SettingSpec(key: $key, type: SettingType::Text, label: $label,
                help: '定価 '.Money::format((int) $cell['price'])."。空にすると、この種類は「{$name}」の会員にも定価で販売します。",
                pattern: self::AMOUNT, max: 8);
        }

        return $fields;
    }

    public function note(Listing $listing): ?string
    {
        $groups = app(Groups::class)->all();

        if ($groups === []) {
            return 'まだグループがありません。App の「会員グループ」の画面でグループを作ると、ここで表示する相手と種類ごとの卸価格を設定できます。';
        }

        $visibility = app(Groups::class)->visibility($listing->id);
        $only = $visibility === null ? null : collect($groups)->first(static fn (Group $g): bool => $g->id === $visibility);
        $shown = $only === null ? '' : '「'.mb_substr($only->name, 0, 40).'」の会員だけに表示しています。';

        $priced = array_filter(VariantRows::of(collect([$listing])), static fn (array $row): bool => $row['price'] !== null);

        if ($priced === []) {
            return $shown.'値段が見積もりで決まる商品には、卸価格を付けられません。';
        }

        if (self::cells($listing, $groups) === null) {
            return $shown.'種類 × グループの数が '.self::PRICE_FIELDS.' を越えるため、ここでは表示する相手だけを設定できます。卸価格は、App の「会員グループ」の画面の CSV で書き出して、取り込んでください。';
        }

        return $shown === '' ? null : $shown;
    }

    /**
     * @return array<string, bool|string|null>
     */
    public function read(Listing $listing): array
    {
        $groups = app(Groups::class)->all();
        $values = ['visibility' => app(Groups::class)->visibility($listing->id) ?? self::EVERYONE];

        foreach (self::cells($listing, $groups) ?? [] as $key => $cell) {
            $values[$key] = $cell['amount'] === null ? null : (string) $cell['amount'];
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values  核が形（選択肢・数字の桁）を確かめ、全部の欄をそろえた値
     */
    public function write(Listing $listing, array $values, string $actor): void
    {
        $groups = app(Groups::class);

        DB::transaction(function () use ($groups, $listing, $values, $actor): void {
            $visibility = is_string($values['visibility'] ?? null) ? $values['visibility'] : self::EVERYONE;
            $groups->setVisibility($listing, $visibility === self::EVERYONE ? null : $visibility, $actor);

            foreach (self::cells($listing, $groups->all()) ?? [] as $key => $cell) {
                $raw = $values[$key] ?? null;
                $amount = is_string($raw) && $raw !== '' ? (int) $raw : null;

                // 変わった欄だけを書く（書かなかった欄は核が今の値で埋めている）
                if ($amount !== $cell['amount']) {
                    $groups->setPrice($cell['variant'], $cell['group']->id, $amount, $actor, $key);
                }
            }
        });
    }

    /**
     * 卸価格の欄（欄の名前 => 種類・グループ・今の額）。値段が見積もりで決まる種類は入れない。
     * 欄の数が PRICE_FIELDS を越える商品は null（表示する相手の欄だけにする）
     *
     * @param  list<Group>  $groups
     * @return array<string, array{variant: ListingVariant, group: Group, label: string, price: int, amount: ?int}>|null
     */
    private static function cells(Listing $listing, array $groups): ?array
    {
        if ($groups === []) {
            return [];
        }

        $rows = array_values(array_filter(VariantRows::of(collect([$listing])), static fn (array $row): bool => $row['price'] !== null));

        if (count($rows) * count($groups) > self::PRICE_FIELDS) {
            return null;
        }

        $prices = app(Groups::class)->pricesOfListing($listing->id);
        $cells = [];

        foreach ($rows as $row) {
            foreach ($groups as $group) {
                $key = self::key($row['variant']->id, $group->id);

                // 末尾の文字が重なるのは ULID のでたらめな部分がそろった時だけ（ほぼ起きない）。起きたら黙って別の欄に書かないよう止める
                if (isset($cells[$key])) {
                    throw new LogicException("App member-groups: 商品の画面の卸価格の欄の名前 {$key} が重なっています");
                }

                $cells[$key] = ['variant' => $row['variant'], 'group' => $group, 'label' => $row['label'], 'price' => (int) $row['price'], 'amount' => $prices[$row['variant']->id][$group->id] ?? null];
            }
        }

        return $cells;
    }

    /**
     * 卸価格の欄の名前（種類とグループの ID から。並びが変わっても同じ）
     */
    public static function key(string $variantId, string $groupId): string
    {
        return 'p_'.substr(strtolower($variantId), -12).'_'.substr(strtolower($groupId), -8);
    }

    /**
     * @param  list<Group>  $groups
     */
    private static function visibilityField(array $groups): SettingSpec
    {
        $options = [self::EVERYONE => 'すべての人に表示'];

        foreach ($groups as $group) {
            $options[$group->mark()] = '「'.mb_substr($group->name, 0, 40).'」の会員だけに表示';
        }

        return new SettingSpec(key: 'visibility', type: SettingType::Choice, label: 'この商品を表示する相手',
            help: 'グループの会員だけに表示すると、ほかの方には、ショップの一覧・検索・商品の画面・カートに表示されず、URL を開いても見つかりません。商品フィードとサイトマップにも載せません。',
            options: $options, default: self::EVERYONE);
    }
}
