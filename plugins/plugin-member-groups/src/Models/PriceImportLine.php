<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * 取り込みの 1 行: 反映する卸価格 1 つ（CSV の行 × グループ。ready → applied か、反映の時に変わっていれば skipped）か、
 * 反映しない CSV の行 1 つ（skipped と理由）。書くのは PriceImports だけ
 *
 * @property string $id
 * @property string $import_id
 * @property int $line
 * @property string $status
 * @property ?string $reason
 * @property ?string $listing_id
 * @property ?string $variant_id
 * @property ?string $group_id
 * @property ?int $amount_before
 * @property ?int $amount
 */
final class PriceImportLine extends Model
{
    use HasUlids;

    protected $table = 'member_groups_import_lines';

    protected $fillable = ['import_id', 'line', 'status', 'reason', 'listing_id', 'variant_id', 'group_id', 'amount_before', 'amount'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['line' => 'integer', 'amount_before' => 'integer', 'amount' => 'integer'];
    }
}
