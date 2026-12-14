<?php

declare(strict_types=1);

namespace App\Core\Theme;

use Composer\Semver\VersionParser;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * 子テーマの親（theme.json の parent。ADR 0028 の 5″・区切り 2d）。親のテーマの名前と、合わせて作った親のバージョンの範囲
 * （composer の範囲の書き方。例: ^0.1）。子テーマは変えたい画面と宣言だけを持ち、無いものは親から読む。親子は 1 段だけ
 */
final readonly class ThemeParent
{
    /** バージョンの範囲の長さの上限（composer の範囲の書き方で足りる長さ） */
    public const int MAX_VERSION = 64;

    /** バージョンの範囲に書ける文字（数字・英字・. * ^ ~ < > = | , 空白 -）。範囲として読めるかは composer/semver で確かめる */
    private const string VERSION = '/\A[0-9A-Za-z.*^~<>=|, -]{1,'.self::MAX_VERSION.'}\z/';

    public function __construct(
        public string $theme,
        public string $version,
    ) {}

    /**
     * theme.json の parent を読む。形が違えば登録で止める（書き間違いのまま、子テーマが黙って使えなくなるのを防ぐ）
     *
     * @param  string  $child  子テーマの名前（自分を親にするのを断る）
     */
    public static function fromManifest(mixed $parent, string $child): self
    {
        if (! is_array($parent) || array_is_list($parent) || array_diff(array_map('strval', array_keys($parent)), ['theme', 'version']) !== [] || ! array_key_exists('theme', $parent) || ! array_key_exists('version', $parent)) {
            throw new InvalidArgumentException("テーマ {$child}: theme.json の parent は {\"theme\": 親の名前, \"version\": 親のバージョンの範囲} の形で書きます");
        }

        $theme = $parent['theme'];
        $version = $parent['version'];

        if (! is_string($theme) || preg_match(ThemeRegistry::NAME, $theme) !== 1) {
            throw new InvalidArgumentException("テーマ {$child}: theme.json の parent.theme は親のテーマの名前です（英小文字で始まる英小文字・数字・ハイフン）");
        }

        if ($theme === $child) {
            throw new InvalidArgumentException("テーマ {$child}: 自分を親テーマにはできません");
        }

        if (! is_string($version) || preg_match(self::VERSION, $version) !== 1) {
            throw new InvalidArgumentException("テーマ {$child}: theme.json の parent.version は親のバージョンの範囲です（composer の書き方。例: ^0.1。".self::MAX_VERSION.' 文字まで）');
        }

        try {
            (new VersionParser)->parseConstraints($version);
        } catch (UnexpectedValueException $e) {
            throw new InvalidArgumentException("テーマ {$child}: theme.json の parent.version を範囲として読めません（{$version}）", previous: $e);
        }

        return new self($theme, $version);
    }
}
