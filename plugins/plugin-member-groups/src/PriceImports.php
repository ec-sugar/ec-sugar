<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups;

use App\Core\Event\EventStore;
use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\ListingVariant;
use App\Core\Plugin\AdminPage\AdminActionRefused;
use App\Core\Plugin\AdminPage\AdminRecordNotFound;
use Carbon\CarbonImmutable;
use EcSugar\PluginMemberGroups\Models\GroupPrice;
use EcSugar\PluginMemberGroups\Models\PriceImport;
use EcSugar\PluginMemberGroups\Models\PriceImportLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * 卸価格の CSV の取り込み（ADR 0051 の決まり）。書くのはここだけ。
 *
 * 1. create: ファイルを読み、行ごとに「反映する卸価格（今の額 → 新しい額）」「変わらない」「反映しない（理由）」を決めて、確認待ちの記録を作る。卸価格はまだ変えない
 * 2. apply: 店の人が 1 件の画面で中身を見て押すと（お金の段階）、反映する卸価格を Groups::setPrice で 1 つずつ変える（member_group.price_set も 1 つずつ残る）。
 *    取り込んだ後に変わった卸価格（ほかの人が商品の画面で変えた）・消えたグループや種類は飛ばす（理由つき）
 * 3. discard: 取りやめる（卸価格は変えない）
 *
 * どれも連鎖のロック（EventStore::lock()）の後に記録の行のロックを取り、同じトランザクションでイベントを残す
 * （member_group.prices_imported・prices_applied・prices_discarded。中身は件数と空の欄の扱いだけ）。1 つの取り込みは 1 回だけ反映できる
 */
final class PriceImports
{
    /** 1 つの取り込みで変える卸価格の数の上限（反映は 1 つずつ核の書き込みを通るので、1 回の操作が長くなりすぎないように） */
    public const int MAX_CHANGES = 5000;

    public const array BLANKS = ['clear' => '空の欄は「卸価格なし」にする', 'keep' => '空の欄は今のままにする'];

    /** 反映しない理由（店の人に見せる文） */
    public const array REASONS = [
        'bad_variant' => '種類ID の形が違います',
        'unknown_variant' => '種類が見つかりません（削除した種類か、ほかのお店の種類です）',
        'duplicate' => '同じ種類の行が前にあります',
        'bad_amount' => '卸価格の形が違います（1〜99,999,999 の整数か、空にします）',
        'quoted' => '値段が見積もりで決まる商品には、卸価格を付けられません',
        'changed' => '取り込んだ後に卸価格が変わったため、反映しませんでした',
        'gone' => 'グループか種類が削除されたため、反映しませんでした',
    ];

    public function __construct(private readonly EventStore $events) {}

    /**
     * @throws ValidationException 読めない・列が無い・行が多すぎる（file）、空の欄の扱いが違う（blank）
     */
    public function create(string $content, string $blank, string $actor): string
    {
        if (! isset(self::BLANKS[$blank])) {
            throw ValidationException::withMessages(['blank' => '空の欄の扱いを選んでください。']);
        }

        $file = PriceCsv::read($content);

        return DB::transaction(function () use ($content, $blank, $file, $actor): string {
            $this->events->lock();
            [$lines, $unchanged, $skipped] = $this->evaluate($file['rows'], $blank === 'clear');
            $ready = count(array_filter($lines, static fn (array $l): bool => $l['status'] === 'ready'));

            if ($ready > self::MAX_CHANGES) {
                throw ValidationException::withMessages(['file' => '変える卸価格が多すぎます（'.number_format($ready).' 件。1 回に '.number_format(self::MAX_CHANGES).' 件まで）。分けて取り込んでください。']);
            }

            $import = PriceImport::query()->create([
                'status' => 'pending',
                'blank' => $blank,
                'file_hash' => hash('sha256', $content),
                'rows_count' => count($file['rows']),
                'ready_count' => $ready,
                'unchanged_count' => $unchanged,
                'skipped_count' => $skipped,
                'created_by' => $actor,
            ]);
            $now = CarbonImmutable::now();

            foreach (array_chunk($lines, 500) as $chunk) {
                PriceImportLine::query()->insert(array_map(static fn (array $l): array => [
                    'id' => strtolower((string) Str::ulid()), 'import_id' => $import->id, 'created_at' => $now, 'updated_at' => $now,
                ] + $l, $chunk));
            }

            $this->events->append('member_group.prices_imported', 'member_group_import', $import->id, [
                'rows' => count($file['rows']),
                'ready' => $ready,
                'unchanged' => $unchanged,
                'skipped' => $skipped,
                'blank' => $blank,
            ], $actor);

            return $import->id;
        });
    }

    /**
     * 反映する卸価格を反映する。確認待ちでなければ断る
     *
     * @throws AdminActionRefused
     * @throws AdminRecordNotFound
     */
    public function apply(string $id, string $actor): void
    {
        $groups = app(Groups::class);

        DB::transaction(function () use ($id, $actor, $groups): void {
            $this->events->lock();
            $import = $this->pending($id);
            $applied = 0;

            foreach ($import->lines()->where('status', 'ready')->orderBy('line')->orderBy('id')->lockForUpdate()->get() as $line) {
                $reason = $this->applyLine($groups, $line, $actor);
                $line->forceFill($reason === null ? ['status' => 'applied'] : ['status' => 'skipped', 'reason' => $reason])->save();
                $applied += $reason === null ? 1 : 0;
            }

            $import->forceFill(['status' => 'applied', 'applied_count' => $applied, 'decided_by' => $actor, 'decided_at' => CarbonImmutable::now()])->save();
            $this->events->append('member_group.prices_applied', 'member_group_import', $import->id, ['applied' => $applied, 'skipped' => $import->ready_count - $applied], $actor);
        });
    }

    /**
     * 取りやめる（卸価格は変えない）。確認待ちでなければ断る
     */
    public function discard(string $id, string $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $this->events->lock();
            $import = $this->pending($id);
            $import->forceFill(['status' => 'discarded', 'decided_by' => $actor, 'decided_at' => CarbonImmutable::now()])->save();
            $this->events->append('member_group.prices_discarded', 'member_group_import', $import->id, ['rows' => $import->rows_count], $actor);
        });
    }

    private function pending(string $id): PriceImport
    {
        $import = PriceImport::query()->whereKey(strtolower($id))->lockForUpdate()->first() ?? throw new AdminRecordNotFound;

        if ($import->status !== 'pending') {
            throw new AdminActionRefused('この取り込みは、すでに反映したか、取りやめています。');
        }

        return $import;
    }

    /**
     * 1 つの卸価格を反映する。反映できなければ理由
     */
    private function applyLine(Groups $groups, PriceImportLine $line, string $actor): ?string
    {
        $variant = $line->variant_id === null ? null : ListingVariant::query()->find($line->variant_id);

        if ($variant === null || $line->group_id === null) {
            return 'gone';
        }

        $now = GroupPrice::query()->where('variant_id', $variant->id)->where('group_id', $line->group_id)->lockForUpdate()->value('amount');

        // 取り込んだ時の額と違えば（商品の画面で変えた・ほかの取り込みを反映した）、確認した中身と違うので変えない
        if (($now === null ? null : (int) $now) !== $line->amount_before) {
            return 'changed';
        }

        try {
            $groups->setPrice($variant, $line->group_id, $line->amount, $actor);
        } catch (ValidationException) {
            return 'gone';
        }

        return null;
    }

    /**
     * 行ごとに決める（反映する卸価格・変わらない行・反映しない行）
     *
     * @param  list<array{line: int, variant: string, cells: array<string, string>}>  $rows
     * @return array{0: list<array{line: int, status: string, reason: ?string, listing_id: ?string, variant_id: ?string, group_id: ?string, amount_before: ?int, amount: ?int}>, 1: int, 2: int}
     */
    private function evaluate(array $rows, bool $clearBlank): array
    {
        $ids = [];

        foreach ($rows as $row) {
            $id = self::variantId($row['variant']);

            if ($id !== null) {
                $ids[$id] = true;
            }
        }

        $variants = collect();
        $current = [];

        foreach (array_chunk(array_keys($ids), 1000) as $chunk) {
            $variants = $variants->merge(ListingVariant::query()->whereIn('id', $chunk)->get()->keyBy('id'));

            foreach (GroupPrice::query()->whereIn('variant_id', $chunk)->get(['variant_id', 'group_id', 'amount']) as $price) {
                $current[$price->variant_id][$price->group_id] = $price->amount;
            }
        }

        $listings = Listing::query()->whereIn('id', $variants->pluck('listing_id')->unique()->values()->all())->get()->keyBy('id');
        $lines = [];
        $seen = [];
        $unchanged = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $id = self::variantId($row['variant']);
            $variant = $id === null ? null : $variants->get($id);
            $listing = $variant === null ? null : $listings->get($variant->listing_id);
            $amounts = [];
            $bad = false;

            foreach ($row['cells'] as $groupId => $raw) {
                $amount = self::amount($raw);
                $bad = $bad || $amount === false;
                $amounts[$groupId] = $amount;
            }

            $reason = match (true) {
                $id === null => 'bad_variant',
                $variant === null || $listing === null => 'unknown_variant',
                isset($seen[$id]) => 'duplicate',
                $variant->price($listing) === null => 'quoted',
                $bad => 'bad_amount',
                default => null,
            };

            if ($reason !== null) {
                $lines[] = ['line' => $row['line'], 'status' => 'skipped', 'reason' => $reason, 'listing_id' => $listing?->id, 'variant_id' => $variant?->id, 'group_id' => null, 'amount_before' => null, 'amount' => null];
                $skipped++;

                continue;
            }

            $seen[$variant->id] = true;
            $changes = 0;

            foreach ($amounts as $groupId => $amount) {
                // 空の欄（null）は、選んだ扱いで「卸価格なし」か「今のまま」
                if ($amount === null && ! $clearBlank) {
                    continue;
                }

                $before = $current[$variant->id][$groupId] ?? null;

                if ($before !== $amount) {
                    $lines[] = ['line' => $row['line'], 'status' => 'ready', 'reason' => null, 'listing_id' => $listing->id, 'variant_id' => $variant->id, 'group_id' => $groupId, 'amount_before' => $before, 'amount' => $amount];
                    $changes++;
                }
            }

            $unchanged += $changes === 0 ? 1 : 0;
        }

        return [$lines, $unchanged, $skipped];
    }

    private static function variantId(string $raw): ?string
    {
        $id = strtolower(trim(mb_convert_kana($raw, 'as')));

        return preg_match('/\A[0-9a-hjkmnp-tv-z]{26}\z/', $id) === 1 ? $id : null;
    }

    /**
     * 欄の額。空は null、形の違う額は false（全角の数字・桁の区切りのコンマ・¥ と円は読む）
     */
    private static function amount(string $raw): int|false|null
    {
        // 全角の ￥ は半角に直すと別の文字（\）になることがあるので、直す前にも除く
        $strip = '/[\s,，¥￥円]/u';
        $value = (string) preg_replace($strip, '', mb_convert_kana((string) preg_replace($strip, '', $raw), 'as'));

        if ($value === '') {
            return null;
        }

        if (preg_match('/\A[0-9]{1,8}\z/', $value) !== 1) {
            return false;
        }

        $amount = (int) $value;

        return $amount >= 1 && $amount <= Groups::MAX_AMOUNT ? $amount : false;
    }
}
