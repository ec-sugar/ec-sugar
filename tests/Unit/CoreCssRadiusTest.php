<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 核が描くショップの部品（購入まわりと App の部品）の角は、テーマの角（--sugar-radius・--sugar-button-radius）に従う。
 *
 * 2026-12-01 に、クーポンの欄が 0.5rem の決め打ちで、角の無いテーマ（kinari の「四角」など）でも丸いと分かった。
 * 調べると apps.css の約 40 か所が同じで、店の人が「四角」を選んでも App の部品だけ丸かった。
 * 角を決め打ちに戻すと、テーマの選択が黙って効かなくなるので、ここで止める。
 *
 * 円そのもの（写真のスライダーの点・区画の番号やアイコン）は sections.css・photo-slider.css にあり、ここでは見ない。
 */
final class CoreCssRadiusTest extends TestCase
{
    /** 角をテーマに従わせる核の CSS */
    private const array FILES = ['resources/storefront/apps.css', 'resources/storefront/purchase.css'];

    public function test_core_parts_take_the_corner_from_the_theme(): void
    {
        foreach (self::FILES as $file) {
            $css = (string) file_get_contents(dirname(__DIR__, 2).'/'.$file);
            preg_match_all('/border-radius\s*:\s*([^;]+);/', $css, $matches);

            $this->assertNotEmpty($matches[1], "{$file} に角の指定が無い（読む場所を間違えている）");

            foreach ($matches[1] as $value) {
                $this->assertTrue(
                    trim($value) === '0' || str_contains($value, 'var(--sugar-radius') || str_contains($value, 'var(--sugar-button-radius'),
                    "{$file} の border-radius: {$value} はテーマの角に従っていない（--sugar-radius か --sugar-button-radius を使う）",
                );
            }
        }
    }
}
