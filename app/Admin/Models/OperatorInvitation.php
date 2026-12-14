<?php

declare(strict_types=1);

namespace App\Admin\Models;

use App\Admin\Models\Casts\OperatorEmail;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * 店の人の招待（ADR 0116）。作る・受ける・取り消すのは ShopInvitations だけ
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $email 暗号文で持つ（ADR 0112 と同じ cast）
 * @property string $email_index
 * @property string $level read | operate | money | owner
 * @property string $token_hash
 * @property string|null $invited_by
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $accepted_at
 * @property string|null $accepted_by
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable $created_at
 */
final class OperatorInvitation extends Model
{
    use CentralConnection;
    use HasUlids;

    protected $table = 'operator_invitations';

    protected $fillable = ['tenant_id', 'email', 'email_index', 'level', 'token_hash', 'invited_by', 'expires_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email' => OperatorEmail::class,
            'expires_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * まだ受けられる（受けていない・取り消していない・期限の前）
     */
    public function isPending(): bool
    {
        return $this->accepted_at === null && $this->revoked_at === null && $this->expires_at->isFuture();
    }
}
