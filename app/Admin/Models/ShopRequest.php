<?php

declare(strict_types=1);

namespace App\Admin\Models;

use App\Admin\Models\Casts\OperatorEmail;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * 店を作る依頼（ADR 0117）。作る・進める・終えるのは ShopProvisioning だけ
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $domain
 * @property string $name
 * @property string $owner_email
 * @property string $owner_email_index
 * @property string $status queued | creating | created | failed
 * @property string|null $owner_count_index 数える時だけの正規化をしたアドレスの HMAC（1 メール 1 店。ADR 0118）
 * @property string|null $failure
 * @property string|null $requested_by
 * @property string $source admin | signup
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable $created_at
 */
final class ShopRequest extends Model
{
    use CentralConnection;
    use HasUlids;

    protected $table = 'shop_requests';

    protected $fillable = ['tenant_id', 'domain', 'name', 'owner_email', 'owner_email_index', 'requested_by'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'queued', 'source' => 'admin'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'owner_email' => OperatorEmail::class,
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
