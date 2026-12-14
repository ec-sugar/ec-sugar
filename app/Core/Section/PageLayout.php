<?php

declare(strict_types=1);

namespace App\Core\Section;

use Closure;
use Illuminate\Validation\ValidationException;

/**
 * 外枠の区画（レイアウトのセクション。ADR 0039 の作って決めたこと）: お知らせの帯・ヘッダー・フッターのように、
 * テーマの外枠（layout）がどの画面でもトップの並びの値を読んで描く区画。編集の画面は、どのページの編集でもこの区画を「全部の画面」の枠に出し、
 * 直した値はトップの並びの区画として保存する（新しい置き場は作らない）。
 *
 * - 判定はここだけ: トップに置ける種類のうち、テーマが宣言した種類（核の汎用の区画と App の区画は入らない）で、どのパターンにもページに描く部品が無いもの
 *   （部品の有無は SectionResolver::drawsInPage が答える）。種類の名前では決めない
 * - 位置（上か下か）: テーマの最初の並び（pages.home.default）で、ページに描く最初の区画より前にあれば上、後ろなら下。最初の並びに無ければ上
 * - 決まった並びのトップ（pages を書かない今の書き方のテーマ）には無い（どの区画も外枠が名前で読むので、分けて見せる意味が無い）
 *
 * @phpstan-import-type Placed from SectionValues
 */
final readonly class PageLayout
{
    public const string TOP = 'top';

    public const string BOTTOM = 'bottom';

    /**
     * @param  array<string, self::TOP|self::BOTTOM>  $positions  種類 => 上か下か
     */
    private function __construct(public array $positions) {}

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * @param  Closure(string, string): bool  $draws  種類 × パターンをページに描く部品があるか（SectionResolver::drawsInPage）
     */
    public static function of(SectionSchema $schema, Closure $draws): self
    {
        $home = $schema->page('home');

        if ($home === null || $home->fixed) {
            return self::none();
        }

        $layout = [];
        foreach ($home->types as $type) {
            $spec = $schema->has($type) ? $schema->section($type) : null;

            if ($spec !== null && array_filter(array_keys($spec->patterns), static fn (string $pattern): bool => $draws($type, $pattern)) === []) {
                $layout[$type] = true;
            }
        }

        // 最初の並びで、ページに描く最初の区画の位置
        $body = null;
        foreach ($home->default as $i => $entry) {
            if (! isset($layout[$entry['type']])) {
                $body = $i;

                break;
            }
        }

        $positions = [];
        foreach (array_keys($layout) as $type) {
            $at = null;
            foreach ($home->default as $i => $entry) {
                if ($entry['type'] === $type) {
                    $at = $i;

                    break;
                }
            }

            $positions[$type] = $at === null || $body === null || $at < $body ? self::TOP : self::BOTTOM;
        }

        return new self($positions);
    }

    public function has(string $type): bool
    {
        return isset($this->positions[$type]);
    }

    /**
     * @return self::TOP|self::BOTTOM|null
     */
    public function position(string $type): ?string
    {
        return $this->positions[$type] ?? null;
    }

    /**
     * 並びの中の外枠の区画だけ（並びの順のまま）
     *
     * @param  list<Placed>  $sections
     * @return list<Placed>
     */
    public function pick(array $sections): array
    {
        return array_values(array_filter($sections, fn (array $s): bool => $this->has($s['type'])));
    }

    /**
     * 自由なページの編集の画面から受け取った外枠の区画を確かめる（保存のとき）。中の形はトップの宣言どおりに SectionValues が確かめ、
     * 外枠の区画でない種類は断る。誤りの道筋は layout.0.values.text の形
     *
     * @return list<Placed>
     *
     * @throws ValidationException
     */
    public function validate(SectionSchema $schema, PageSpec $home, mixed $input): array
    {
        $errors = [];

        if (is_array($input) && array_is_list($input)) {
            foreach ($input as $i => $entry) {
                $type = is_array($entry) ? ($entry['type'] ?? null) : null;

                if (! is_string($type) || ! $this->has($type)) {
                    $errors["layout.{$i}.type"] = '全部の画面に共通のセクションではありません。';
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        try {
            return SectionValues::validatePage($schema, $home, $input);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(self::rename($e->errors()));
        }
    }

    /**
     * トップの並びの外枠の区画を、受け取った値に差し替える。ほかの区画（ページに描く区画）は動かさない。
     * 同じ ID・同じ種類の区画だけを差し替え、送らなかった外枠の区画は残す（編集の画面は外枠の区画を消せない）。
     * トップにまだ無い外枠の区画は、上なら先頭の外枠の区画の後ろへ、下なら最後へ足す
     *
     * @param  list<Placed>  $home  トップの今の並び（今の宣言で読み直したもの）
     * @param  list<Placed>  $layout  確かめた外枠の区画
     * @return list<Placed>
     *
     * @throws ValidationException 同じ ID のほかの区画がある・1 つのページに置ける数を越える
     */
    public function merge(SectionSchema $schema, array $home, array $layout): array
    {
        $byId = array_column($home, null, 'id');
        $index = array_flip(array_column($home, 'id'));
        $out = $home;
        $errors = [];
        $top = [];
        $bottom = [];

        foreach ($layout as $i => $section) {
            $current = $byId[$section['id']] ?? null;

            if ($current === null) {
                if ($this->position($section['type']) === self::BOTTOM) {
                    $bottom[] = $section;
                } else {
                    $top[] = $section;
                }

                continue;
            }

            // ほかの区画（ページに描く区画・別の種類）の ID を指して書き換えない
            if ($current['type'] !== $section['type']) {
                $errors["layout.{$i}.id"] = 'セクションの ID が重複しています。';

                continue;
            }

            $out[$index[$section['id']]] = $section;
        }

        // 上の外枠の区画は、先頭に続く上の外枠の区画の後ろへ
        $head = 0;
        while (isset($out[$head]) && $this->position($out[$head]['type']) === self::TOP) {
            $head++;
        }
        array_splice($out, $head, 0, $top);
        $out = [...$out, ...$bottom];

        $counts = array_count_values(array_column($out, 'type'));
        foreach ($layout as $i => $section) {
            $spec = $schema->section($section['type']);

            if ($spec?->limit !== null && $counts[$section['type']] > $spec->limit) {
                $errors["layout.{$i}.type"] = "「{$spec->label}」は 1 つのページに {$spec->limit} 個までです。";
            }
        }

        if (count($out) > PageSpec::MAX_SECTIONS) {
            $errors['layout'] = '1 つのページに置けるセクションは '.PageSpec::MAX_SECTIONS.' 個までです。';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /**
     * 誤りの道筋の頭を sections から layout へ
     *
     * @template T
     *
     * @param  array<array-key, T>  $errors
     * @return array<string, T>
     */
    public static function rename(array $errors): array
    {
        $out = [];
        foreach ($errors as $path => $messages) {
            $out[preg_replace('/\Asections(?=\.|\z)/', 'layout', (string) $path) ?? (string) $path] = $messages;
        }

        return $out;
    }
}
