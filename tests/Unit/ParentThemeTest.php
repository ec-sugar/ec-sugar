<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Theme\ThemeDefinition;
use App\Core\Theme\ThemeRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * 親テーマ（ADR 0028 の 5″・区切り 2d）。子テーマは theme.json の parent で親と親のバージョンの範囲を書き、宣言は親に足すか
 * 上書きするだけ。親は全部の登録の後に探し、親が無い・範囲の外・親も子・合わせた宣言の形が違う子は「使えない」（入っていないのと同じ扱い）
 */
final class ParentThemeTest extends TestCase
{
    /** @var list<string> 作った一時のフォルダ */
    private array $folders = [];

    protected function tearDown(): void
    {
        foreach ($this->folders as $folder) {
            array_map('unlink', glob("{$folder}/*") ?: []);
            @rmdir($folder);
        }

        parent::tearDown();
    }

    private static function themes(): string
    {
        return dirname(__DIR__).'/Support/Themes';
    }

    /**
     * テスト用の親子（parent・child）。子を親より先に登録する（boot の順は決まっていない）
     */
    private function family(?string $childSheet = 'child.css'): ThemeRegistry
    {
        $registry = new ThemeRegistry;
        $registry->register(new ThemeDefinition('child', '子', 2, 'theme-child', $childSheet, manifest: self::themes().'/child/theme.json'));
        $registry->register(new ThemeDefinition('parent', '親', 2, 'theme-parent', 'parent.css', manifest: self::themes().'/parent/theme.json'));

        return $registry;
    }

    /**
     * 一時のフォルダにテーマを置く（theme.json と、あれば composer.json・見本の絵）
     *
     * @param  array<string, mixed>  $manifest
     * @param  array<string, mixed>|null  $composer
     */
    private function folder(array $manifest, ?array $composer = null, ?string $shot = null): string
    {
        $folder = sys_get_temp_dir().'/parent-theme-'.bin2hex(random_bytes(6));
        mkdir($folder);
        $this->folders[] = $folder;
        file_put_contents("{$folder}/theme.json", (string) json_encode($manifest));

        if ($composer !== null) {
            file_put_contents("{$folder}/composer.json", (string) json_encode($composer));
        }

        if ($shot !== null) {
            file_put_contents("{$folder}/{$shot}", "\xFF\xD8\xFF\xE0".str_repeat('x', 32));
        }

        return "{$folder}/theme.json";
    }

    public function test_a_child_adds_to_and_overrides_the_parents_declarations(): void
    {
        $registry = $this->family();
        $child = $registry->get('child');
        $parent = $registry->get('parent');
        $sections = $child->schema()->sections;

        // 足す（banner）・上書き（hero は子の宣言で丸ごと。欄 lead が増える）・親のまま（notice）
        $this->assertSame(['hero', 'notice', 'banner'], array_keys($sections));
        $this->assertSame('ヒーロー（子）', $sections['hero']->label);
        $this->assertSame(['heading', 'lead'], array_keys($sections['hero']->fields));
        $this->assertSame('お知らせ（親）', $sections['notice']->label);
        $this->assertSame(['hero', 'notice'], array_keys($parent->schema()->sections));
        $this->assertSame(['hero', 'notice', 'banner'], $child->schema()->page('home')?->types);

        // 見た目は種類ごと: 色の組は足す、字は名前ごとに上書き、色の名前（tokens）と主な色は親のまま
        $style = $child->style;
        $this->assertNotNull($style);
        $this->assertSame(['light', 'warm', 'night'], array_keys($style->palettes));
        $this->assertSame(['gothic' => 'ゴシック', 'mincho' => 'すべて明朝'], $style->fonts);
        $this->assertSame(['band-strong'], $style->tokens);
        $this->assertTrue($style->accent);
        $this->assertSame('rich', $child->motion);
        $this->assertSame('subtle', $parent->motion);

        // 親の定義を持ち、CSS は親を先に子を後に
        $this->assertSame('parent', $child->parentTheme?->name);
        $this->assertSame('parent', $child->parent?->theme);
        $this->assertSame(['parent.css', 'child.css'], $child->stylesheets());
        $this->assertSame(['parent.css'], $parent->stylesheets());
        // 子は CSS を持たなくてよい（親の CSS だけで描く）
        $this->assertSame(['parent.css'], $this->family(null)->get('child')->stylesheets());
        $this->assertSame(['parent', 'child'], [$parent->name, $child->name]);
        $this->assertEqualsCanonicalizing(['child', 'parent'], $registry->names());
    }

    public function test_a_child_that_writes_nothing_keeps_the_parents_declarations_and_screenshot(): void
    {
        $registry = new ThemeRegistry;
        $parentManifest = (array) json_decode((string) file_get_contents(self::themes().'/parent/theme.json'), true);
        $registry->register(new ThemeDefinition('base', '親', 2, 'theme-base', 'base.css', manifest: $this->folder(['screenshot' => 'shot.jpg'] + $parentManifest, ['name' => 'x/theme-base', 'version' => '0.3.1'], 'shot.jpg')));
        $registry->register(new ThemeDefinition('quiet', '何も書かない子', 2, 'theme-quiet', null, manifest: $this->folder(['theme_api' => 2, 'parent' => ['theme' => 'base', 'version' => '~0.3.0']])));
        $registry->register(new ThemeDefinition('shot', '絵だけの子', 2, 'theme-shot', null, manifest: $this->folder(['theme_api' => 2, 'parent' => ['theme' => 'base', 'version' => '>=0.3 <1'], 'screenshot' => 'own.jpg'], null, 'own.jpg')));

        $base = $registry->get('base');
        $quiet = $registry->get('quiet');
        $this->assertEquals($base->schema(), $quiet->schema());
        $this->assertEquals($base->style, $quiet->style);
        $this->assertSame($base->motion, $quiet->motion);
        // 見本の絵: 書かなければ親の絵、書けば自分のフォルダの絵
        $this->assertSame($base->screenshot, $quiet->screenshot);
        $this->assertNotNull($quiet->screenshot);
        $this->assertStringEndsWith('/own.jpg', (string) $registry->get('shot')->screenshot);
    }

    public function test_the_parents_version_comes_from_its_package(): void
    {
        // 公式テーマ kinari（composer の記録と composer.json で 0.1.0）を親にする
        $registry = new ThemeRegistry;
        $kinari = dirname(__DIR__, 2).'/plugins/theme-kinari/theme.json';
        $registry->register(new ThemeDefinition('kinari', 'kinari', 2, 'theme-kinari', 'k.css', manifest: $kinari));
        $registry->register(new ThemeDefinition('fits', '合う', 2, 'theme-fits', null, manifest: $this->folder(['theme_api' => 2, 'parent' => ['theme' => 'kinari', 'version' => '^0.1']])));
        $registry->register(new ThemeDefinition('later', '合わない', 2, 'theme-later', null, manifest: $this->folder(['theme_api' => 2, 'parent' => ['theme' => 'kinari', 'version' => '^1.0']])));

        $this->assertTrue($registry->has('fits'));
        $this->assertSame(array_keys($registry->get('kinari')->schema()->sections), array_keys($registry->get('fits')->schema()->sections));
        $this->assertFalse($registry->has('later'));
        $this->assertSame(['later'], array_map(static fn (ThemeDefinition $t): string => $t->name, $registry->unavailable()));
        $this->assertStringContainsString('バージョン 0.1.0', (string) $registry->unavailable()[0]->unavailable);
    }

    public function test_a_child_without_a_usable_parent_is_registered_but_cannot_be_used(): void
    {
        $registry = $this->family();
        $child = ['theme_api' => 2];
        $registry->register(new ThemeDefinition('stray', '範囲の外', 2, 'theme-stray', null, manifest: self::themes().'/stray/theme.json'));
        $registry->register(new ThemeDefinition('orphan', '親が無い', 2, 'theme-orphan', null, manifest: $this->folder($child + ['parent' => ['theme' => 'missing', 'version' => '*']])));
        $registry->register(new ThemeDefinition('grandchild', '孫', 2, 'theme-grandchild', null, manifest: $this->folder($child + ['parent' => ['theme' => 'child', 'version' => '*']])));
        $registry->register(new ThemeDefinition('unversioned', '版の無い親', 2, 'theme-unversioned', 'u.css', manifest: $this->folder(['theme_api' => 2, 'sections' => []])));
        $registry->register(new ThemeDefinition('blind', '版の分からない親の子', 2, 'theme-blind', null, manifest: $this->folder($child + ['parent' => ['theme' => 'unversioned', 'version' => '*']])));
        // 合わせた宣言の形が違う（テーマが宣言できない種類の欄）。子の側の書き間違いも、親の更新で合わなくなったのも同じく使えない
        $registry->register(new ThemeDefinition('broken', '合わない宣言', 2, 'theme-broken', null, manifest: $this->folder($child + [
            'parent' => ['theme' => 'parent', 'version' => '^1.2'],
            'sections' => ['hero' => ['label' => 'x', 'fields' => ['a' => ['type' => 'html', 'label' => 'x']]]],
        ])));

        $reasons = [];
        foreach ($registry->unavailable() as $theme) {
            $reasons[$theme->name] = (string) $theme->unavailable;
        }

        $this->assertSame(['stray', 'orphan', 'grandchild', 'blind', 'broken'], array_keys($reasons));
        $this->assertStringContainsString('バージョン 1.2.0 は、この子テーマが対応する範囲（^2.0）の外', $reasons['stray']);
        $this->assertStringContainsString('親テーマ「missing」が入っていません', $reasons['orphan']);
        $this->assertStringContainsString('も子テーマです（親子は 1 階層だけ）', $reasons['grandchild']);
        $this->assertStringContainsString('バージョンが分かりません', $reasons['blind']);
        $this->assertStringContainsString('合わせた宣言の形が違います', $reasons['broken']);

        foreach (array_keys($reasons) as $name) {
            // 入っていないテーマと同じ扱い（選べない・描けない）
            $this->assertFalse($registry->has($name), $name);
            $this->assertNotContains($name, $registry->names(), $name);

            try {
                $registry->get($name);
                $this->fail("{$name} を get できてしまった");
            } catch (InvalidArgumentException) {
                // 期待どおり
            }
        }

        $this->assertEqualsCanonicalizing(['child', 'parent', 'unversioned'], $registry->names());
    }

    public function test_the_parent_is_looked_up_again_after_more_themes_register(): void
    {
        $registry = new ThemeRegistry;
        $registry->register(new ThemeDefinition('child', '子', 2, 'theme-child', null, manifest: self::themes().'/child/theme.json'));
        // 親の前に読むと使えない。親が後から登録されたら使える（boot の順に頼らない）
        $this->assertFalse($registry->has('child'));
        $registry->register(new ThemeDefinition('parent', '親', 2, 'theme-parent', 'parent.css', manifest: self::themes().'/parent/theme.json'));
        $this->assertTrue($registry->has('child'));
        $this->assertSame([], $registry->unavailable());
    }

    public function test_a_broken_parent_entry_is_refused_at_registration(): void
    {
        $cases = [
            '自分を親に' => ['parent' => ['theme' => 'mine', 'version' => '*']],
            '対応でない' => ['parent' => 'parent'],
            '並び' => ['parent' => ['parent', '^1.0']],
            '知らないキー' => ['parent' => ['theme' => 'parent', 'version' => '^1.0', 'path' => '../../etc']],
            'version が無い' => ['parent' => ['theme' => 'parent']],
            '名前の形' => ['parent' => ['theme' => '../parent', 'version' => '^1.0']],
            '名前が大文字' => ['parent' => ['theme' => 'Parent', 'version' => '^1.0']],
            'version が数' => ['parent' => ['theme' => 'parent', 'version' => 1]],
            'version が長すぎる' => ['parent' => ['theme' => 'parent', 'version' => '^1.0 || '.str_repeat('1', 60)]],
            'version に使えない文字' => ['parent' => ['theme' => 'parent', 'version' => '^1.0; rm']],
            'version を範囲として読めない' => ['parent' => ['theme' => 'parent', 'version' => '^^1']],
            'sections が並び' => ['parent' => ['theme' => 'parent', 'version' => '^1.0'], 'sections' => ['hero']],
            'style が文字' => ['parent' => ['theme' => 'parent', 'version' => '^1.0'], 'style' => 'dark'],
            '見本の絵が外を指す' => ['parent' => ['theme' => 'parent', 'version' => '^1.0'], 'screenshot' => '../shot.jpg'],
        ];

        foreach ($cases as $label => $manifest) {
            try {
                (new ThemeRegistry)->register(new ThemeDefinition('mine', '私の', 2, 'theme-mine', null, manifest: $this->folder(['theme_api' => 2] + $manifest)));
                $this->fail("{$label}: 登録できてしまった");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // 子でないテーマは CSS を持つ
        $this->expectException(InvalidArgumentException::class);
        (new ThemeRegistry)->register(new ThemeDefinition('alone', 'CSS の無いテーマ', 2, 'theme-alone', null, manifest: self::themes().'/parent/theme.json'));
    }
}
