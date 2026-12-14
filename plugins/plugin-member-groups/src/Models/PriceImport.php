<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 取り込んだ卸価格の CSV 1 つ（確認待ち pending → 反映した applied・取りやめた discarded）。書くのは PriceImports だけ（連鎖のロックとイベント）
 *
 * @property string $id
 * @property string $status
 * @property string $blank
 * @property string $file_hash
 * @property int $rows_count
 * @property int $ready_count
 * @property int $unchanged_count
 * @property int $skipped_count
 * @property int $applied_count
 * @property string $created_by
 * @property ?string $decided_by
 * @property ?CarbonImmutable $decided_at
 * @property ?CarbonImmutable $created_at
 */
final class PriceImport extends Model
{
    use HasUlids;

    protected $table = 'member_groups_imports';

    protected $fillable = ['status', 'blank', 'file_hash', 'rows_count', 'ready_count', 'unchanged_count', 'skipped_count', 'applied_count', 'created_by', 'decided_by', 'decided_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rows_count' => 'integer',
            'ready_count' => 'integer',
            'unchanged_count' => 'integer',
            'skipped_count' => 'integer',
            'applied_count' => 'integer',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return HasMany<PriceImportLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PriceImportLine::class, 'import_id');
    }
}
