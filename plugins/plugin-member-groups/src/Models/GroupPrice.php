<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 種類 × グループの卸価格（ADR 0114。税込みの円で、単価そのもの）。変えるのは GroupPrices だけ。主キーは 2 列なので、行は種類とグループで引く
 *
 * @property string $variant_id
 * @property string $group_id
 * @property string $listing_id
 * @property int $amount
 */
final class GroupPrice extends Model
{
    protected $table = 'member_groups_prices';

    protected $primaryKey = null;

    public $incrementing = false;

    protected $fillable = ['variant_id', 'group_id', 'listing_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }
}
