<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 会員の台帳ごとの入っているグループ（ADR 0114。会員は 1 つのグループにだけ入る）。変えるのは Groups だけ
 *
 * @property string $customer_account_id
 * @property string $group_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class GroupMember extends Model
{
    protected $table = 'member_groups_members';

    protected $primaryKey = 'customer_account_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['customer_account_id', 'group_id'];
}
