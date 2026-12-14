<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 店が作るグループ（ADR 0114。「卸」「法人」など）。変えるのは Groups だけ
 *
 * @property string $id
 * @property string $name
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Group extends Model
{
    use HasUlids;

    protected $table = 'member_groups_groups';

    protected $fillable = ['name', 'position'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /**
     * 確かめの画面の指紋とイベントに入る印（ID を小文字に。グループごとに変わらない）
     */
    public function mark(): string
    {
        return strtolower($this->id);
    }
}
