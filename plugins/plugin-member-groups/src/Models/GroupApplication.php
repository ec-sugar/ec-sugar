<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups\Models;

use App\Core\Crypto\Casts\TenantEncrypted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * 法人・卸のお申し込み 1 件（ADR 0114 の 5）。書くのは Applications だけ（連鎖のロック → 行のロック → 同じトランザクションでイベント。
 * 結果のメールを送った印 mailed_at だけは SendApplicationMail が 1 文で付ける）。
 * 会社名・部署・電話・ご利用の目的は店の鍵で暗号化する（ADR 0010。探さないのでブラインドインデックスは無い）
 *
 * @property string $id
 * @property string $customer_account_id
 * @property string $company
 * @property ?string $department
 * @property ?string $phone
 * @property ?string $purpose
 * @property string $status
 * @property ?string $group_id
 * @property ?string $decided_by
 * @property ?CarbonImmutable $decided_at
 * @property ?CarbonImmutable $mailed_at
 * @property ?CarbonImmutable $created_at
 * @property ?CarbonImmutable $updated_at
 */
final class GroupApplication extends Model
{
    use HasUlids;

    public const string PENDING = 'pending';

    public const string APPROVED = 'approved';

    public const string DECLINED = 'declined';

    protected $table = 'member_groups_applications';

    protected $fillable = ['customer_account_id', 'company', 'department', 'phone', 'purpose', 'status', 'group_id', 'decided_by', 'decided_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company' => TenantEncrypted::class,
            'department' => TenantEncrypted::class,
            'phone' => TenantEncrypted::class,
            'purpose' => TenantEncrypted::class,
            'decided_at' => 'immutable_datetime',
            'mailed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
