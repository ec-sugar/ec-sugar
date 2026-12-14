<?php

declare(strict_types=1);

namespace App\Core\Theme;

use App\Core\Section\SectionSchema;
use LogicException;

/**
 * テーマの定義。テーマのパッケージは自分のサービスプロバイダでこれを ThemeRegistry に登録する。
 *
 * テーマは「テーマ API」のバージョンを宣言する（CONCEPT 7「テーマ API はバージョン固定」）。店頭はテーマに決まった名前の
 * 画面（必ず持つのは layout・home・products・product・error。購入まわりなどは任意で、無ければ核の画面。ADR 0028 の 4）と、
 * 決まった形のデータ（docs/design/theme-api.md）だけを渡す。テーマは DB に触らない。
 *
 * 子テーマは theme.json の parent で親を指し、変えたい画面と宣言だけを持つ（ThemeRegistry が親と合わせ、ThemeViews が画面を子 → 親の順に探す）。
 */
final readonly class ThemeDefinition
{
    /**
     * 動きの強さ（theme.json の motion。docs/design/theme-api.md の「動き」）。外枠が <html data-motion="…"> に出し、核の動きの部品（CSS と JS）が読む。
     * none は動かさない、subtle は押した・開いた・変わった時だけ短く、rich はスクロールで浮かぶ・写真のゆっくりした拡大まで
     */
    public const array MOTIONS = ['none', 'subtle', 'rich'];

    public const string MOTION_DEFAULT = 'subtle';

    /**
     * @param  string  $name  テーマの名前（英小文字・数字・ハイフン）
     * @param  int  $themeApi  合わせて作ったテーマ API のバージョン
     * @param  string  $views  Blade の名前空間（loadViewsFrom の第 2 引数）
     * @param  string|null  $stylesheet  Vite の入口（リポジトリの根からの道筋。外枠は stylesheets() を @vite に渡す）。持たなくてよいのは子テーマだけ（親の CSS で描く）
     * @param  string|null  $manifest  theme.json の道筋（区画の宣言。ADR 0028。登録に必ず要る）
     * @param  SectionSchema|null  $sections  区画の宣言（ThemeRegistry が theme.json から作って入れる。テーマは渡さない）
     * @param  string  $motion  動きの強さ（theme.json の motion。none・subtle・rich。ThemeRegistry が入れる。テーマは渡さない）
     * @param  string|null  $screenshot  見本の絵（theme.json の screenshot。管理画面の「デザイン」のテーマの札に出す）の道筋。
     *                                   theme.json と同じフォルダの中のファイルだけ（ThemeRegistry が確かめて入れる。テーマは渡さない）
     * @param  ThemeStyle|null  $style  店の人が選べる見た目（theme.json の style。ADR 0097）。宣言しないテーマは null（何も選べない。ThemeRegistry が入れる）
     * @param  ThemeParent|null  $parent  子テーマの親（theme.json の parent。ThemeRegistry が入れる。テーマは渡さない）
     * @param  ThemeDefinition|null  $parentTheme  親テーマの定義（全部の登録の後に ThemeRegistry が親を探して入れる。使える子テーマだけ）
     * @param  string|null  $unavailable  使えない理由（親が入っていない・親のバージョンが範囲の外など。ThemeRegistry が入れる）。
     *                                    使えないテーマは登録簿の has・get・names・forTenant に出ず、管理画面の一覧に理由つきで出るだけ
     */
    public function __construct(
        public string $name,
        public string $label,
        public int $themeApi,
        public string $views,
        public ?string $stylesheet,
        public ?string $manifest = null,
        public ?SectionSchema $sections = null,
        public string $motion = self::MOTION_DEFAULT,
        public ?string $screenshot = null,
        public ?ThemeStyle $style = null,
        public ?ThemeParent $parent = null,
        public ?ThemeDefinition $parentTheme = null,
        public ?string $unavailable = null,
    ) {}

    /**
     * 区画の宣言（登録の後は必ずある）
     */
    public function schema(): SectionSchema
    {
        return $this->sections ?? throw new LogicException("テーマ {$this->name} は登録の前です（セクションの宣言が無い）");
    }

    public function withManifest(SectionSchema $sections, string $motion, ?string $screenshot = null, ?ThemeStyle $style = null, ?ThemeDefinition $parentTheme = null): self
    {
        return new self($this->name, $this->label, $this->themeApi, $this->views, $this->stylesheet, $this->manifest, $sections, $motion, $screenshot, $style, $this->parent, $parentTheme);
    }

    /**
     * 親を探す前の子テーマ。宣言は親と合わせてから確かめるので、ここでは親と自分の見本の絵だけを持つ
     */
    public function withParent(ThemeParent $parent, ?string $screenshot): self
    {
        return new self($this->name, $this->label, $this->themeApi, $this->views, $this->stylesheet, $this->manifest, null, $this->motion, $screenshot, null, $parent);
    }

    /**
     * 使えない子テーマ（親が入っていない・親のバージョンが範囲の外・親も子テーマ・親と合わせた宣言の形が違う）
     */
    public function unavailableBecause(string $reason): self
    {
        return new self($this->name, $this->label, $this->themeApi, $this->views, $this->stylesheet, $this->manifest, null, $this->motion, $this->screenshot, null, $this->parent, null, $reason);
    }

    /**
     * 外枠が読む CSS（Vite の入口）。子テーマは親の CSS を先に、自分の CSS を後に重ねる（同じ強さの規則は子が勝つ）。
     * 外枠は @vite([...$theme->stylesheets(), $storefrontScript]) と書く（子テーマが親の外枠を使っても、子の CSS まで読まれるように）
     *
     * @return list<string>
     */
    public function stylesheets(): array
    {
        return array_values(array_filter([$this->parentTheme?->stylesheet, $this->stylesheet], static fn (?string $sheet): bool => $sheet !== null && $sheet !== ''));
    }

    public function view(string $name): string
    {
        return "{$this->views}::{$name}";
    }
}
