<?php

declare(strict_types=1);

namespace App\Core\Theme;

use App\Core\Section\InvalidSectionSchemaException;
use App\Core\Section\SectionSchema;
use App\Models\Tenant;
use Composer\InstalledVersions;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use InvalidArgumentException;
use JsonException;
use UnexpectedValueException;

/**
 * 入っているテーマの登録簿。テーマ API のバージョンが合わないテーマは受け付けない（更新でテーマが壊れたまま動かさない）。
 *
 * 子テーマ（theme.json の parent。ADR 0028 の 5″・区切り 2d）は、親を全部の登録の後に探す（サービスプロバイダの boot の順は
 * 決まっていないので、子が親より先に登録されることがある）。登録簿を初めて読む時に親を探し、登録が増えたら探し直す。
 * 親が入っていない・親のバージョンが範囲の外・親も子テーマ・親と合わせた宣言の形が違う子テーマは「使えない」: 入っていない
 * テーマと同じ扱い（has・get・names・forTenant に出ない。店が選んでいても既定のテーマで描く）で、管理画面の一覧に理由つきで出る（unavailable）
 */
final class ThemeRegistry
{
    // 店頭がテーマに約束していること（画面の名前と渡すデータの形）のバージョン。変えるときは docs/design/theme-api.md と一緒に上げる
    // 2 は区画の宣言（theme.json。ADR 0028）。1（店の設定の見せ方の項目を読む形）は区切り 2c でやめた
    public const int API_VERSION = 2;

    /** テーマの名前の形（英小文字で始まる英小文字・数字・ハイフン、2〜32 文字） */
    public const string NAME = '/\A[a-z][a-z0-9-]{1,31}\z/';

    /** theme.json の大きさの上限（バイト） */
    private const int MAX_MANIFEST_BYTES = 65536;

    /** 親テーマのバージョンを読む composer.json の大きさの上限（バイト） */
    private const int MAX_COMPOSER_BYTES = 65536;

    /** 見本の絵（theme.json の screenshot）の大きさの上限（バイト） */
    public const int MAX_SCREENSHOT_BYTES = 524288;

    /**
     * 見本の絵のファイルの名前の形。theme.json と同じフォルダの中のファイルだけ（/ や .. を書けないので、外のファイルを指せない）。
     * 拡張子で種類を決める（配るときの Content-Type。中身の頭の印も配るときに確かめる）
     */
    public const string SCREENSHOT_NAME = '/\A[a-z0-9][a-z0-9_-]{0,63}\.(png|jpg|jpeg|webp)\z/';

    /** theme.json に書けるキー（parent は子テーマだけ） */
    private const array MANIFEST_KEYS = ['theme_api', 'parent', 'sections', 'pages', 'motion', 'screenshot', 'style'];

    /** @var array<string, ThemeDefinition> 登録したテーマ（子テーマは親を探す前の形） */
    private array $registered = [];

    /** @var array<string, array<string, mixed>> 登録したテーマの theme.json の中身（子テーマが親の宣言と合わせるのに使う） */
    private array $manifests = [];

    /** @var array<string, ThemeDefinition>|null 親を探した後のテーマ（使えない子テーマも理由つきで）。登録が増えたら作り直す */
    private ?array $resolved = null;

    public function register(ThemeDefinition $theme): void
    {
        if (preg_match(self::NAME, $theme->name) !== 1) {
            throw new InvalidArgumentException("テーマの名前が不正です: {$theme->name}");
        }

        if ($theme->themeApi !== self::API_VERSION) {
            throw new InvalidArgumentException("テーマ {$theme->name} はテーマ API {$theme->themeApi} 用です（店頭は ".self::API_VERSION.'）');
        }

        if (isset($this->registered[$theme->name])) {
            throw new InvalidArgumentException("テーマが二重に登録されています: {$theme->name}");
        }

        [$manifest, $path] = $this->read($theme);

        if (array_key_exists('parent', $manifest)) {
            $this->registered[$theme->name] = $this->asChild($theme, $manifest, $path);
        } else {
            if ($theme->stylesheet === null || $theme->stylesheet === '') {
                throw new InvalidArgumentException("テーマ {$theme->name}: CSS（stylesheet）を持つ（持たなくてよいのは子テーマだけ）");
            }

            [$sections, $style, $motion] = self::declarations($theme, $manifest);
            $this->registered[$theme->name] = $theme->withManifest($sections, $motion, self::screenshot($theme, $path, $manifest['screenshot'] ?? null), $style);
        }

        $this->manifests[$theme->name] = $manifest;
        // 親は全部の登録の後に探す（次に登録簿を読む時に、増えたテーマも入れて探し直す）
        $this->resolved = null;
    }

    /**
     * theme.json を読む（形の大枠だけ。中身の確かめは declarations）。theme.json はテーマのパッケージの中のデータで、コードではない（ADR 0028。2026-10-29）
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function read(ThemeDefinition $theme): array
    {
        $path = $theme->manifest ?? throw new InvalidArgumentException("テーマ {$theme->name}: theme.json を持つ（セクションの宣言。ADR 0028）");
        $size = is_file($path) ? filesize($path) : false;

        if ($size === false || $size > self::MAX_MANIFEST_BYTES) {
            throw new InvalidArgumentException("テーマ {$theme->name}: theme.json が無いか、大きすぎます");
        }

        try {
            $manifest = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("テーマ {$theme->name}: theme.json を読めません（{$e->getMessage()}）", previous: $e);
        }

        if (! is_array($manifest) || array_is_list($manifest) || array_diff(array_map('strval', array_keys($manifest)), self::MANIFEST_KEYS) !== []) {
            throw new InvalidArgumentException("テーマ {$theme->name}: theme.json に書けるのは ".implode('・', self::MANIFEST_KEYS).' だけです');
        }

        if (($manifest['theme_api'] ?? null) !== $theme->themeApi) {
            throw new InvalidArgumentException("テーマ {$theme->name}: theme.json の theme_api が登録と違います");
        }

        /** @var array<string, mixed> $manifest */
        return [$manifest, $path];
    }

    /**
     * 子テーマ。親の形と、自分の見本の絵（自分のフォルダの中）はここで確かめて止める（書き間違い）。
     * 宣言（sections・pages・style・motion）は親と合わせてから確かめるので、ここでは対応（{…}）であることだけを見る
     *
     * @param  array<string, mixed>  $manifest
     */
    private function asChild(ThemeDefinition $theme, array $manifest, string $path): ThemeDefinition
    {
        $parent = ThemeParent::fromManifest($manifest['parent'], $theme->name);

        foreach (['sections', 'pages', 'style'] as $key) {
            $value = $manifest[$key] ?? [];

            if (! is_array($value) || ($value !== [] && array_is_list($value))) {
                throw new InvalidArgumentException("テーマ {$theme->name}: theme.json の {$key} は名前 => 宣言の対応（{…}）で書きます（親の宣言に足すか、同じ名前を上書きする）");
            }
        }

        return $theme->withParent($parent, self::screenshot($theme, $path, $manifest['screenshot'] ?? null));
    }

    /**
     * 区画の宣言・見た目・動きの強さを確かめて作る（形が違えば例外）
     *
     * @param  array<string, mixed>  $manifest
     * @return array{0: SectionSchema, 1: ThemeStyle|null, 2: string}
     */
    private static function declarations(ThemeDefinition $theme, array $manifest): array
    {
        try {
            // pages（ページに置ける区画と最初の並び。ADR 0039）は書かなくてよい。書かなければ決まった並びのトップとして読む
            $sections = SectionSchema::fromManifest(
                is_array($manifest['sections'] ?? null) ? $manifest['sections'] : throw new InvalidSectionSchemaException('sections', 'セクションの宣言が要る'),
                $manifest['pages'] ?? null,
            );
            // 店の人が選べる見た目（ADR 0097。書かなくてよい。書かなければ何も選べない）
            $style = array_key_exists('style', $manifest) ? ThemeStyle::fromManifest($manifest['style']) : null;
        } catch (InvalidSectionSchemaException $e) {
            throw new InvalidArgumentException("テーマ {$theme->name}: theme.json の {$e->getMessage()}", previous: $e);
        }

        // 動きの強さ（書かなければ控えめ）。決まった値のほかは書き間違いとして登録で止める（外枠の data-motion に出す値を絞る）
        $motion = array_key_exists('motion', $manifest) ? $manifest['motion'] : ThemeDefinition::MOTION_DEFAULT;

        if (! is_string($motion) || ! in_array($motion, ThemeDefinition::MOTIONS, true)) {
            throw new InvalidArgumentException("テーマ {$theme->name}: theme.json の motion は ".implode('・', ThemeDefinition::MOTIONS).' のどれかです');
        }

        return [$sections, $style, $motion];
    }

    /**
     * 見本の絵（theme.json の screenshot。書かなくてよい）。theme.json と同じフォルダの中の png・jpg・webp のファイルの名前で書く。
     * 形が違う・無い・大きすぎるときは登録で止める（書き間違いのまま、管理画面で絵が出ないことに気づかないのを防ぐ）
     */
    private static function screenshot(ThemeDefinition $theme, string $manifest, mixed $name): ?string
    {
        if ($name === null) {
            return null;
        }

        if (! is_string($name) || preg_match(self::SCREENSHOT_NAME, $name) !== 1) {
            throw new InvalidArgumentException("テーマ {$theme->name}: theme.json の screenshot は、theme.json と同じフォルダの png・jpg・webp のファイルの名前で書きます（英小文字・数字・_・-）");
        }

        // 名前に / を書けないので同じフォルダの中だが、置いたものがシンボリックリンクで外を指していても断る
        $folder = realpath(dirname($manifest));
        $path = realpath(dirname($manifest).'/'.$name);
        $size = $folder !== false && $path !== false && dirname($path) === $folder && is_file($path) ? filesize($path) : false;

        if ($path === false || $size === false || $size === 0 || $size > self::MAX_SCREENSHOT_BYTES) {
            throw new InvalidArgumentException("テーマ {$theme->name}: 見本の絵 {$name} が無いか、大きすぎます（".(self::MAX_SCREENSHOT_BYTES / 1024).'KB まで）');
        }

        return $path;
    }

    /**
     * 親を探した後のテーマ（初めて読む時と、登録が増えた後に作り直す）
     *
     * @return array<string, ThemeDefinition>
     */
    private function resolved(): array
    {
        if ($this->resolved === null) {
            $this->resolved = array_map(fn (ThemeDefinition $theme): ThemeDefinition => $theme->parent === null ? $theme : $this->resolveChild($theme), $this->registered);
        }

        return $this->resolved;
    }

    /**
     * 子テーマの親を探し、宣言を親と合わせる。使えなければ理由を持たせる（例外にしない: 親の更新で子が合わなくなっても、ショップと管理画面は止めない）
     */
    private function resolveChild(ThemeDefinition $child): ThemeDefinition
    {
        $ref = $child->parent ?? throw new InvalidArgumentException("テーマ {$child->name} は子テーマではありません");
        $parent = $this->registered[$ref->theme] ?? null;

        if ($parent === null) {
            return $child->unavailableBecause("親テーマ「{$ref->theme}」が入っていません");
        }

        if ($parent->parent !== null) {
            return $child->unavailableBecause("親テーマ「{$ref->theme}」も子テーマです（親子は 1 階層だけ）");
        }

        $version = self::packageVersion($parent);

        if ($version === null) {
            return $child->unavailableBecause("親テーマ「{$ref->theme}」のバージョンが分かりません（親のパッケージの composer.json の version）");
        }

        if (! Semver::satisfies($version, $ref->version)) {
            return $child->unavailableBecause("親テーマ「{$ref->theme}」のバージョン {$version} は、この子テーマが対応する範囲（{$ref->version}）の外です");
        }

        try {
            [$sections, $style, $motion] = self::declarations($child, self::merge($this->manifests[$parent->name], $this->manifests[$child->name]));
        } catch (InvalidArgumentException $e) {
            return $child->unavailableBecause("親テーマ「{$ref->theme}」と合わせた宣言の形が違います（{$e->getMessage()}）");
        }

        // 見本の絵は、子が書かなければ親の絵
        return $child->withManifest($sections, $motion, $child->screenshot ?? $parent->screenshot, $style, $parent);
    }

    /**
     * 子の theme.json を親の theme.json に重ねる。sections・pages は名前ごとに足すか丸ごと上書き、style は種類ごと
     * （palettes・fonts・radius は名前ごとに足すか上書き、tokens は足す、accent は上書き）、motion は上書き。書かなければ親のまま。
     * 親の宣言を消すことはできない（親を更新しても、子が頼っている宣言が子の側から消えることはない）
     *
     * @param  array<string, mixed>  $parent
     * @param  array<string, mixed>  $child
     * @return array<string, mixed>
     */
    public static function merge(array $parent, array $child): array
    {
        $merged = $parent;

        foreach (['sections', 'pages'] as $key) {
            if (is_array($child[$key] ?? null)) {
                $merged[$key] = array_replace(is_array($parent[$key] ?? null) ? $parent[$key] : [], $child[$key]);
            }
        }

        if (is_array($child['style'] ?? null)) {
            $style = is_array($parent['style'] ?? null) ? $parent['style'] : [];

            foreach ($child['style'] as $key => $value) {
                $base = $style[$key] ?? null;
                $style[$key] = is_array($base) && is_array($value)
                    ? (array_is_list($base) && array_is_list($value) ? array_values(array_unique([...$base, ...$value], SORT_REGULAR)) : array_replace($base, $value))
                    : $value;
            }

            $merged['style'] = $style;
        }

        if (array_key_exists('motion', $child)) {
            $merged['motion'] = $child['motion'];
        }

        // 見本の絵は道筋がフォルダごとに違うので、重ねずに子か親の確かめた道筋を使う（resolveChild）
        unset($merged['screenshot'], $merged['parent']);

        return $merged;
    }

    /**
     * テーマのパッケージのバージョン（親テーマの範囲と比べる）。theme.json と同じフォルダの composer.json の name で composer の記録を引き
     * （入れた場所がこのフォルダのときだけ。名前だけなら名乗れる）、無ければ composer.json の version。どちらも無い・読めなければ null
     */
    private static function packageVersion(ThemeDefinition $theme): ?string
    {
        $folder = $theme->manifest === null ? false : realpath(dirname($theme->manifest));
        $file = $folder === false ? null : $folder.'/composer.json';
        $size = $file !== null && is_file($file) ? filesize($file) : false;

        if ($file === null || $size === false || $size > self::MAX_COMPOSER_BYTES) {
            return null;
        }

        try {
            $composer = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($composer)) {
            return null;
        }

        $version = null;
        $name = $composer['name'] ?? null;

        if (is_string($name) && InstalledVersions::isInstalled($name)) {
            $installed = InstalledVersions::getInstallPath($name);
            $version = $installed !== null && realpath($installed) === $folder ? InstalledVersions::getPrettyVersion($name) : null;
        }

        $version ??= is_string($composer['version'] ?? null) ? $composer['version'] : null;

        if ($version === null || strlen($version) > ThemeParent::MAX_VERSION) {
            return null;
        }

        try {
            (new VersionParser)->normalize($version);
        } catch (UnexpectedValueException) {
            return null;
        }

        return $version;
    }

    public function get(string $name): ThemeDefinition
    {
        $theme = $this->resolved()[$name] ?? null;

        if ($theme === null || $theme->unavailable !== null) {
            throw new InvalidArgumentException("入っていないテーマです: {$name}");
        }

        return $theme;
    }

    /**
     * 全店の既定のテーマ（config('storefront.theme')）
     */
    public function active(): ThemeDefinition
    {
        return $this->get((string) config('storefront.theme'));
    }

    /**
     * この店のテーマ（テナントの data.theme）。未設定か、入っていないテーマ（外したテーマなど）・使えない子テーマなら既定のテーマで描く
     */
    public function forTenant(Tenant $tenant): ThemeDefinition
    {
        $name = $tenant->getAttribute('theme');

        return is_string($name) && $this->has($name) ? $this->resolved()[$name] : $this->active();
    }

    /**
     * 使えるテーマか（使えない子テーマは入っていないテーマと同じく偽）
     */
    public function has(string $name): bool
    {
        return isset($this->resolved()[$name]) && $this->resolved()[$name]->unavailable === null;
    }

    /**
     * 使えるテーマの名前（登録した順）
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys(array_filter($this->resolved(), static fn (ThemeDefinition $theme): bool => $theme->unavailable === null));
    }

    /**
     * 使えない子テーマ（理由は unavailable。管理画面のテーマの一覧に、選べない札として出す）
     *
     * @return list<ThemeDefinition>
     */
    public function unavailable(): array
    {
        return array_values(array_filter($this->resolved(), static fn (ThemeDefinition $theme): bool => $theme->unavailable !== null));
    }
}
