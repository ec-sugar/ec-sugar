<?php

declare(strict_types=1);

namespace App\Storefront\View;

use App\Core\Theme\ThemeDefinition;
use Closure;
use Illuminate\Support\Facades\View;
use Illuminate\View\FileViewFinder;

/**
 * 子テーマ（ADR 0028 の 5″・区切り 2d）の画面の探し方。子テーマで描く間だけ、Blade の名前空間を次のように重ねる:
 *
 * - 子の名前空間（例 theme-mine::）: 子のフォルダ → 親のフォルダ（子に無い画面は親から）
 * - 親の名前空間（例 theme-kinari::）: 子のフォルダ → 親のフォルダ（親の画面の中の @include('theme-kinari::sections.hero') も子の差し替えが効く）
 *
 * 描き終えたら元に戻す（親そのもので描く時に子のフォルダが混ざらない）。Blade の探し方は名前ごとに見つけた道筋を覚えるので
 * （FileViewFinder の views）、重ねる時と戻す時に忘れさせる。テーマは自分の部品を自分の名前空間で書いたまま（書き換えない）で子を持てる。
 * 子でないテーマでは何もしない（今のテーマの描き方は変わらない）
 */
final class ThemeViews
{
    /**
     * 今重ねている子テーマ（重ねていなければ null）
     *
     * @var array{theme: string, base: array<string, list<string>>, layered: array<string, list<string>>}|null
     */
    private static ?array $active = null;

    /**
     * $theme で描く間だけ名前空間を重ねて $render を呼ぶ。同じ子テーマの中から呼ばれたら（入れ子）そのまま呼ぶ
     *
     * @template T
     *
     * @param  Closure(): T  $render
     * @return T
     */
    public static function within(ThemeDefinition $theme, Closure $render): mixed
    {
        $finder = View::getFinder();
        $want = $theme->parentTheme === null ? null : $theme->name;
        $previous = self::$active;

        if (! $finder instanceof FileViewFinder || $want === ($previous['theme'] ?? null)) {
            return $render();
        }

        // 別のテーマで描く間は、前の重ねを外す（ふつうは起きない。子の中で親や別のテーマを描いても混ざらないように）
        if ($previous !== null) {
            self::apply($finder, $previous['base']);
        }

        self::$active = $want === null ? null : self::layer($finder, $theme);
        $finder->flush();

        try {
            return $render();
        } finally {
            if (self::$active !== null) {
                self::apply($finder, self::$active['base']);
            }

            if ($previous !== null) {
                self::apply($finder, $previous['layered']);
            }

            self::$active = $previous;
            $finder->flush();
        }
    }

    /**
     * 子と親の名前空間を「子のフォルダ → 親のフォルダ」に重ね、戻すための元の並びと一緒に返す
     *
     * @return array{theme: string, base: array<string, list<string>>, layered: array<string, list<string>>}
     */
    private static function layer(FileViewFinder $finder, ThemeDefinition $theme): array
    {
        $parent = $theme->parentTheme === null ? '' : $theme->parentTheme->views;
        $hints = $finder->getHints();
        $base = [$theme->views => array_values($hints[$theme->views] ?? []), $parent => array_values($hints[$parent] ?? [])];
        $paths = array_values(array_unique([...$base[$theme->views], ...$base[$parent]]));
        $layered = [$theme->views => $paths, $parent => $paths];
        self::apply($finder, $layered);

        return ['theme' => $theme->name, 'base' => $base, 'layered' => $layered];
    }

    /**
     * @param  array<string, list<string>>  $hints
     */
    private static function apply(FileViewFinder $finder, array $hints): void
    {
        foreach ($hints as $namespace => $paths) {
            $finder->replaceNamespace($namespace, $paths);
        }
    }
}
