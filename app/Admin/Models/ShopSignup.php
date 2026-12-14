<?php

declare(strict_types=1);

namespace App\Admin\Models;

use App\Admin\Models\Casts\OperatorEmail;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * 店の申し込み（ADR 0118）。作る・進めるのは ShopSignups だけ
 *
 * @property string $id
 * @property string $email
 * @property string $email_index
 * @property string $code_hash
 * @property string $browser_hash
 * @property int $attempts
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $terms_accepted_at
 * @property string|null $terms_url
 * @property string|null $shop_request_id
 * @property CarbonImmutable $created_at
 */
final class ShopSignup extends Model
{
    use CentralConnection;
    use HasUlids;

    protected $table = 'shop_signups';

    protected $fillable = ['email', 'email_index', 'code_hash', 'browser_hash', 'expires_at'];

    /** @var array<string, mixed> */
    protected $attributes = ['attempts' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email' => OperatorEmail::class,
            'attempts' => 'integer',
            'expires_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'terms_accepted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
