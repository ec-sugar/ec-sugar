<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups;

use App\Core\Listing\Enums\ListingStatus;
use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\ListingVariant;
use App\Core\Plugin\AdminPage\AdminCsv;
use App\Core\Plugin\AdminPage\CsvEncoding;
use App\Core\Plugin\Services\AdminFiles;
use Carbon\CarbonImmutable;
use EcSugar\PluginMemberGroups\Models\Group;
use EcSugar\PluginMemberGroups\Models\GroupPrice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * 卸価格の CSV。書き出しは 商品ID・種類ID・商品名・種類・品番・定価 と、グループごとの「卸価格（グループの名前）」の列。
 * 取り込みは同じ形を読む（読むのは「種類ID」と「卸価格（…）」の列だけ。ほかの列は見ない）。文字コードは UTF-8（BOM つき）で書き、
 * 読むのは UTF-8（BOM があれば外す）か Shift_JIS（CP932。表計算のソフトで保存し直した時）。式の無害化・改行・引用符は核（AdminFiles）
 */
final class PriceCsv
{
    /** 1 つのファイルに書き出す・取り込む行の上限（核の書き出しの上限と同じ） */
    public const int MAX_ROWS = AdminFiles::EXPORT_MAX_ROWS;

    public const array TARGETS = ['active' => '公開中の商品', 'all' => 'すべての商品（終了した商品を除く）', 'priced' => '卸価格を入れた種類だけ'];

    private const string ZONE = 'Asia/Tokyo';

    private const array FIXED = ['商品ID', '種類ID', '商品名', '種類', '品番', '定価'];

    /**
     * 書き出しを分ける数（終了を除くすべての種類の数から。1 つのファイルは MAX_ROWS 行まで）
     */
    public static function parts(): int
    {
        $variants = ListingVariant::query()->whereIn('listing_id', self::listings('all')->select('id'))->count();

        return max(1, intdiv($variants + self::MAX_ROWS - 1, self::MAX_ROWS));
    }

    /**
     * @throws ValidationException グループが無い・書き出す種類が無い（欄の名前で）
     */
    public static function export(string $target, int $part): AdminCsv
    {
        $groups = app(Groups::class)->all();

        if ($groups === []) {
            throw ValidationException::withMessages(['target' => 'まだグループがありません。先にグループを作ってください。']);
        }

        if (! isset(self::TARGETS[$target])) {
            throw ValidationException::withMessages(['target' => '書き出す商品を選んでください。']);
        }

        $rows = VariantRows::of(self::listings($target)->get());
        $prices = self::prices(array_map(static fn (array $row): string => $row['variant']->id, $rows));

        if ($target === 'priced') {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => isset($prices[$row['variant']->id])));
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['target' => '書き出す種類がありません。']);
        }

        $slice = array_slice($rows, ($part - 1) * self::MAX_ROWS, self::MAX_ROWS);

        if ($slice === []) {
            throw ValidationException::withMessages(['part' => '書き出す種類は '.number_format(count($rows)).' 件です。範囲を選び直してください。']);
        }

        $header = [...self::FIXED, ...array_map(static fn (Group $g): string => self::column($g->name), $groups)];
        $out = [];

        foreach ($slice as $row) {
            $cells = [$row['listing']->id, $row['variant']->id, $row['listing']->title, $row['label'], (string) $row['variant']->sku, $row['price'] === null ? '' : (string) $row['price']];

            foreach ($groups as $group) {
                $amount = $prices[$row['variant']->id][$group->id] ?? null;
                $cells[] = $amount === null ? '' : (string) $amount;
            }

            $out[] = $cells;
        }

        $name = 'member-group-prices-'.CarbonImmutable::now(self::ZONE)->format('Ymd').($part > 1 ? "-{$part}" : '').'.csv';

        return new AdminCsv($name, CsvEncoding::Utf8Bom, $header, $out);
    }

    /**
     * 取り込んだ CSV を読む。1 行目の「種類ID」と「卸価格（グループの名前）」の列から、行ごとの種類と額の文字を返す（形の確かめは PriceImports）
     *
     * @return array{groups: list<Group>, rows: list<array{line: int, variant: string, cells: array<string, string>}>} cells はグループの ID => 欄の文字
     *
     * @throws ValidationException 読めない・列が無い・知らないグループ・行が無い・多すぎる（file）
     */
    public static function read(string $content): array
    {
        $records = self::records(self::decode($content));
        $header = $records[0] ?? [];
        $variantAt = null;
        $groupsAt = [];
        $byName = collect(app(Groups::class)->all())->keyBy(static fn (Group $g): string => $g->name);

        foreach ($header as $index => $cell) {
            $name = mb_strtolower((string) preg_replace('/[\s\x{3000}]/u', '', mb_convert_kana($cell, 'as')));

            if ($name === '種類id') {
                $variantAt ??= $index;

                continue;
            }

            if (preg_match('/\A卸価格[（(](.+)[）)]\z/u', $cell, $m) !== 1) {
                continue;
            }

            $group = $byName->get(trim($m[1]));

            if ($group === null) {
                throw ValidationException::withMessages(['file' => '「'.mb_substr($cell, 0, 60).'」の列のグループが見つかりません。グループの名前を変えた時は、CSV を書き出し直してください。']);
            }

            if (in_array($group, $groupsAt, true)) {
                throw ValidationException::withMessages(['file' => '「'.mb_substr($cell, 0, 60).'」の列が 2 つあります。']);
            }

            $groupsAt[$index] = $group;
        }

        if ($variantAt === null || $groupsAt === []) {
            throw ValidationException::withMessages(['file' => '1 行目に「種類ID」と「卸価格（グループの名前）」の列が要ります。書き出した CSV の形で取り込んでください。']);
        }

        $rows = [];

        foreach (array_slice($records, 1, null, true) as $index => $cells) {
            if (implode('', $cells) === '') {
                continue;
            }

            $values = [];

            foreach ($groupsAt as $at => $group) {
                $values[$group->id] = $cells[$at] ?? '';
            }

            $rows[] = ['line' => $index + 1, 'variant' => $cells[$variantAt] ?? '', 'cells' => $values];
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'CSV に取り込む行がありません。']);
        }

        return ['groups' => array_values($groupsAt), 'rows' => $rows];
    }

    /**
     * 卸価格の列の名前
     */
    public static function column(string $groupName): string
    {
        return "卸価格（{$groupName}）";
    }

    /**
     * @return Builder<Listing>
     */
    private static function listings(string $target): Builder
    {
        $query = Listing::query()->where('status', '<>', ListingStatus::Archived->value)->orderBy('created_at')->orderBy('id');

        return match ($target) {
            'active' => $query->where('status', ListingStatus::Active->value),
            'priced' => $query->whereIn('id', GroupPrice::query()->select('listing_id')),
            default => $query,
        };
    }

    /**
     * @param  list<string>  $variantIds
     * @return array<string, array<string, int>> 種類 => グループ => 額
     */
    private static function prices(array $variantIds): array
    {
        $out = [];

        foreach (array_chunk($variantIds, 1000) as $chunk) {
            foreach (GroupPrice::query()->whereIn('variant_id', $chunk)->get(['variant_id', 'group_id', 'amount']) as $row) {
                $out[$row->variant_id][$row->group_id] = $row->amount;
            }
        }

        return $out;
    }

    private static function decode(string $content): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        if (mb_check_encoding($content, 'UTF-8')) {
            return $content;
        }

        $text = mb_convert_encoding($content, 'UTF-8', 'CP932');

        if (! mb_check_encoding($text, 'UTF-8')) {
            throw ValidationException::withMessages(['file' => 'このファイルを読み取れません（文字コードは UTF-8 か Shift_JIS にしてください）。']);
        }

        return $text;
    }

    /**
     * @return list<list<string>>
     */
    private static function records(string $text): array
    {
        $handle = fopen('php://temp', 'r+');
        assert($handle !== false);
        fwrite($handle, $text);
        rewind($handle);
        $records = [];

        try {
            while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
                // 前後の空白（全角も）を除く。trim() はバイトで比べるので、全角の空白を渡すと文字の頭のバイトまで削る
                $records[] = array_map(static fn (?string $cell): string => (string) preg_replace('/\A[\s\x{3000}]+|[\s\x{3000}]+\z/u', '', (string) $cell), $cells);

                if (count($records) > self::MAX_ROWS + 1) {
                    throw ValidationException::withMessages(['file' => 'CSV の行が多すぎます（'.number_format(self::MAX_ROWS).' 行まで）。分けて取り込んでください。']);
                }
            }
        } finally {
            fclose($handle);
        }

        return $records;
    }
}
