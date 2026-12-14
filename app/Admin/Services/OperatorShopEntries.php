<?php

declare(strict_types=1);

namespace App\Admin\Services;

use App\Admin\Mail\OperatorShopEntryMail;
use App\Admin\Models\Operator;
use App\Admin\Models\OperatorGrant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * 運営の立ち入り（ADR 0116 の 4・ADR 0046 の 3）。店の人のいる店に、運営（種類 operator）が入ったら記録し、
 * その店の店のオーナー（店の人）に知らせる。同じ人の同じ店への立ち入りは 1 日 1 回（表の一意の索引で決める。同時の 2 つの要求でも 1 回）。
 * 店の人だけがいない店（運営だけで動かしている店。1 店舗の形の運営＝店の人も）では何もしない
 */
final class OperatorShopEntries
{
    /** 店のホームに出す日数 */
    public const int DAYS = 30;

    public function __construct(private readonly AuditLog $audit) {}

    /**
     * EnterTenant が、入ってよいと決めた後に呼ぶ
     */
    public function note(Operator $operator, string $tenantId, string $shopName, ?string $ip = null): void
    {
        if ($operator->isShopPerson()) {
            return;
        }

        $owners = $this->shopOwners($tenantId);

        // 店の人のいない店（運営だけの店）は知らせる相手がいない。店の人はいても店のオーナーが全員止まっている店も、記録だけは残す
        if ($owners === [] && ! $this->hasShopPeople($tenantId)) {
            return;
        }

        $now = CarbonImmutable::now();
        $day = $now->setTimezone((string) config('app.display_timezone', 'Asia/Tokyo'))->toDateString();
        // 今日もう記録した運営 × 店は、要求ごとに書き込みに行かない（見直しの低 4）。本当の 1 回は下の一意の索引で決める
        $seen = 'operator-shop-entry:'.$operator->id.':'.$tenantId.':'.$day;

        if (Cache::has($seen)) {
            return;
        }

        // 行と監査ログは一緒に確定する（行だけ残って、その日の知らせが二度と出ない、を防ぐ）
        $inserted = DB::connection((new Operator)->getConnectionName())->transaction(function () use ($operator, $tenantId, $day, $now, $owners, $ip): bool {
            $inserted = DB::connection((new Operator)->getConnectionName())->table('operator_shop_entries')->insertOrIgnore([
                'id' => (string) Str::ulid(),
                'operator_id' => $operator->id,
                'tenant_id' => $tenantId,
                'entered_on' => $day,
                'first_at' => $now,
            ]) > 0;

            if ($inserted) {
                $this->audit->record('operator.shop_entered', $operator, ['notified' => count($owners)], tenantId: $tenantId, ip: $ip);
            }

            return $inserted;
        });
        Cache::put($seen, true, $now->addDay());

        if (! $inserted) {
            return;
        }

        foreach ($owners as $owner) {
            Mail::to($owner->email)->queue(new OperatorShopEntryMail($owner->name, $shopName, $operator->name, $now));
        }
    }

    /**
     * 店のホームに出す、直近の立ち入り（新しい順）
     *
     * @return list<array{name: string, date: string, first_at: string}>
     */
    public function recent(string $tenantId): array
    {
        return DB::connection((new Operator)->getConnectionName())->table('operator_shop_entries')
            ->join('operators', 'operators.id', '=', 'operator_shop_entries.operator_id')
            ->where('operator_shop_entries.tenant_id', $tenantId)
            ->where('operator_shop_entries.first_at', '>', CarbonImmutable::now()->subDays(self::DAYS))
            ->orderByDesc('operator_shop_entries.first_at')->limit(100)
            ->get(['operators.name', 'operator_shop_entries.entered_on', 'operator_shop_entries.first_at'])
            ->map(static fn (object $row): array => [
                'name' => (string) $row->name,
                'date' => (string) $row->entered_on,
                'first_at' => CarbonImmutable::parse((string) $row->first_at)->utc()->format('Y-m-d\TH:i:s\Z'),
            ])->values()->all();
    }

    /**
     * その店の、有効な店のオーナーの店の人
     *
     * @return list<Operator>
     */
    private function shopOwners(string $tenantId): array
    {
        return Operator::query()->where('kind', Operator::KIND_SHOP)->whereNull('disabled_at')
            ->whereIn('id', OperatorGrant::query()->select('operator_id')->where('tenant_id', $tenantId)->where('owner', true))
            ->get()->all();
    }

    private function hasShopPeople(string $tenantId): bool
    {
        return Operator::query()->where('kind', Operator::KIND_SHOP)
            ->whereIn('id', OperatorGrant::query()->select('operator_id')->where('tenant_id', $tenantId))->exists();
    }
}
