<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * そのグループの会員だけに見せる商品（ADR 0114）。変えるのは GroupListings だけ
 *
 * @property string $listing_id
 * @property string $group_id
 */
final class GroupListing extends Model
{
    protected $table = 'member_groups_listings';

    protected $primaryKey = 'listing_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['listing_id', 'group_id'];
}
