<?php

declare(strict_types=1);

namespace App\Admin\Services;

use App\Admin\Agent\AgentOAuthGrants;
use App\Admin\Models\AgentToken;
use App\Admin\Models\Operator;
use App\Admin\Models\OperatorGrant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 運営の役割と店ごとの権限（ADR 0024）。オーナーは全店・全段階、スタッフは与えた店と段階だけ。
 * 変えたことは監査ログに残す。最後の有効なオーナーは外せない（誰も権限を直せなくなるのを防ぐ）。
 *
 * 店の人（ADR 0116）は種類 shop の運営で、役割はスタッフに固定（DB の制約。setRole も断る）。店ごとの権限に「店のオーナー」（owner）を足した:
 * お金の段階に印を足した行で持つので、店の中の経路が見る段階（LEVELS。EnterTenant の LEVEL）は read・operate・money のまま変わらない。
 * 店のオーナーだけの操作は ownsShop で見る。その店の最後の有効な店のオーナーは外せない
 */
final class OperatorAccess
{
    /** 段階の並び（上は下を含む）。店の中の経路が見る段階 */
    public const array LEVELS = ['read' => 1, 'operate' => 2, 'money' => 3];

    /** 与えられる権限（段階 ＋ 店のオーナー。上は下を含む） */
    public const array GRANTS = ['read' => 1, 'operate' => 2, 'money' => 3, 'owner' => 4];

    public function __construct(private readonly AuditLog $audit) {}

    public function levelFor(Operator $operator, string $tenantId): ?string
    {
        if ($operator->isOperatorOwner()) {
            return 'money';
        }

        $level = OperatorGrant::query()->where('operator_id', $operator->id)->where('tenant_id', $tenantId)->value('level');

        return is_string($level) ? $level : null;
    }

    public function allows(Operator $operator, string $tenantId, string $required): bool
    {
        $level = $this->levelFor($operator, $tenantId);

        return $level !== null && self::LEVELS[$level] >= self::LEVELS[$required];
    }

    /**
     * その店の店のオーナーか（ADR 0116）。運営のオーナーはすべての店の店のオーナー
     */
    public function ownsShop(Operator $operator, string $tenantId): bool
    {
        return $operator->isOperatorOwner()
            || OperatorGrant::query()->where('operator_id', $operator->id)->where('tenant_id', $tenantId)->where('owner', true)->exists();
    }

    /**
     * スタッフが入れる店（オーナーは null = すべて）
     *
     * @return list<string>|null
     */
    public function tenantIds(Operator $operator): ?array
    {
        return $operator->isOperatorOwner() ? null : OperatorGrant::query()->where('operator_id', $operator->id)->pluck('tenant_id')->all();
    }

    public function setRole(Operator $operator, string $role, string $by, ?Operator $actor = null, ?string $ip = null): void
    {
        if (! in_array($role, ['owner', 'staff'], true)) {
            throw new AccessRuleException('役割は owner か staff です');
        }

        // 店の人は運営の役割を持たない（DB の制約でも止まるが、先に分かる言葉で断る）
        if ($operator->isShopPerson()) {
            throw new AccessRuleException('店の人の役割は変えられません（店ごとの権限で、店のオーナーにできます）');
        }

        DB::connection($operator->getConnectionName())->transaction(function () use ($operator, $role, $by, $actor, $ip): void {
            $locked = Operator::query()->whereKey($operator->id)->lockForUpdate()->firstOrFail();

            if ($locked->role === $role) {
                return;
            }

            if ($role === 'staff') {
                $this->keepAnOwner($locked);
            }

            $from = $locked->role;
            $locked->forceFill(['role' => $role])->save();

            // 運営のオーナーは全部の店を持つので、店ごとの権限の行を残さない（残すと店の画面に出る・最後の店のオーナーの数に入る。見直しの低 3）
            if ($role === 'owner') {
                OperatorGrant::query()->where('operator_id', $locked->id)->delete();
            }
            $this->audit->record('operator.role_changed', $actor ?? $locked, ['operator' => $locked->id, 'from' => $from, 'to' => $role, 'by' => $by], ip: $ip);

            // オーナーから外した（全部の店のお金の段階から、与えた店の段階へ下がる）: 鍵を全部取り消す
            if ($from === 'owner') {
                $this->revokeAgentTokens($locked, null, 'role_lowered', $actor, $ip);
            }
        });
    }

    /**
     * スタッフ・店の人の店の権限を置く（null で外す）。owner は店のオーナー（お金の段階 ＋ 印。ADR 0116）
     */
    public function grant(Operator $operator, string $tenantId, ?string $level, string $by, ?Operator $actor = null, ?string $ip = null): void
    {
        if ($level !== null && ! array_key_exists($level, self::GRANTS)) {
            throw new AccessRuleException('権限は read・operate・money・owner か、外すなら none です');
        }

        DB::connection($operator->getConnectionName())->transaction(function () use ($operator, $tenantId, $level, $by, $actor, $ip): void {
            // 運営の行 → 店の権限の行の順に押さえる（AI エージェントの許可・交換・入れ替え〔AgentOAuthGrants・AgentOAuthAuthorizations〕と同じ向き。
            // 系統の取り消しで行き違いの錠の待ち合いを作らない。PR 187 の見直しの低 5）
            $locked = Operator::query()->whereKey($operator->id)->lockForUpdate()->firstOrFail();

            // 運営のオーナーは全部の店を持つので、店ごとの権限は与えない（setRole で上げた時に行を消すのと対）。
            // 手元のモデルでなく、押さえた行で見る（同時にオーナーへ上げられても行を残さない）
            if ($level !== null && $locked->isOperatorOwner()) {
                throw new AccessRuleException('運営のオーナーはすべての店を扱えるので、店ごとの権限は要りません');
            }
            $current = OperatorGrant::query()->where('operator_id', $operator->id)->where('tenant_id', $tenantId)->lockForUpdate()->first();

            $from = $current === null ? null : ($current->owner ? 'owner' : $current->level);

            if ($from === $level) {
                return;
            }

            // 店のオーナーから外す・下げる: その店に有効な店のオーナーがほかにいなければ断る（誰も店のメンバーを直せなくなるのを防ぐ）
            if ($from === 'owner') {
                $this->keepAShopOwner($operator, $tenantId);
            }

            if ($level === null) {
                $current?->delete();
            } else {
                OperatorGrant::query()->updateOrCreate(['operator_id' => $operator->id, 'tenant_id' => $tenantId], ['level' => $level === 'owner' ? 'money' : $level, 'owner' => $level === 'owner']);
            }

            $this->audit->record('operator.grant_changed', $actor ?? $operator, ['operator' => $operator->id, 'tenant' => $tenantId, 'from' => $from, 'to' => $level, 'by' => $by], ip: $ip);

            // 外した・下げた: その人のその店の AI エージェントの鍵を取り消す（戻しても前の鍵は生き返らない。ADR 0101 の作って決めたこと）。
            // 店のオーナーからお金の段階へ下げても、鍵の段階（お金まで）は変わらないので取り消さない
            if ($from !== null && ($level === null || self::LEVELS[$level === 'owner' ? 'money' : $level] < self::LEVELS[$current->level])) {
                $this->revokeAgentTokens($operator, $tenantId, 'grant_lowered', $actor, $ip);
            }
        });
    }

    /**
     * その運営のその店（null なら全部の店）の使える AI エージェントの鍵を取り消す。権限を外す・下げる・オーナーから外す時に、同じトランザクションの中で呼ぶ
     */
    private function revokeAgentTokens(Operator $operator, ?string $tenantId, string $reason, ?Operator $actor, ?string $ip): void
    {
        $now = CarbonImmutable::now();
        // OAuth の許可の系統も一緒に（リフレッシュトークンで新しい鍵を取らせない。ADR 0101）
        $grants = AgentOAuthGrants::revokeFor($operator->id, $tenantId, $reason);
        $count = AgentToken::query()->where('operator_id', $operator->id)->when($tenantId !== null, static fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereNull('revoked_at')->update(['revoked_at' => $now, 'updated_at' => $now]);

        if ($count > 0 || $grants > 0) {
            $this->audit->record('operator.agent_tokens_revoked', $actor ?? $operator, ['operator' => $operator->id, 'count' => $count, 'grants' => $grants, 'reason' => $reason], tenantId: $tenantId, ip: $ip);
        }
    }

    /**
     * この人をその店の店のオーナーから外しても、その店に有効な店のオーナーが 1 人は残るか（ADR 0116）。
     * 店のオーナーがもともといない店（運営だけで動かしている店）は、ここに来ない（外す店のオーナーがいない）
     */
    private function keepAShopOwner(Operator $operator, string $tenantId): void
    {
        // keepAnOwner と同じく、数えるだけでなくほかの店のオーナーの行をロックする（2 人が同時に互いを外して 0 人になるのを防ぐ）
        $others = OperatorGrant::query()->where('tenant_id', $tenantId)->where('owner', true)->where('operator_id', '!=', $operator->id)
            ->whereIn('operator_id', Operator::query()->select('id')->whereNull('disabled_at'))
            ->lockForUpdate()->pluck('id')->all();

        if ($others === []) {
            throw new AccessRuleException('この店の最後の店のオーナーのため、外せません（先にほかのメンバーを店のオーナーにしてください）');
        }
    }

    /**
     * この運営を外したり止めたりしても、有効なオーナーが 1 人は残るか
     */
    public function keepAnOwner(Operator $operator): void
    {
        // ロックはトランザクションの中でしか続かない（外から呼ぶと確かめた直後に外れ、2 人が同時に止めて 0 人になる）
        if (DB::connection($operator->getConnectionName())->transactionLevel() === 0) {
            throw new LogicException('keepAnOwner はトランザクションの中で、止める・役割を変える書き込みと一緒に呼ぶ');
        }

        // 数えるだけでなく行をロックする（2 人のオーナーが同時に互いを外して 0 人になるのを防ぐ。Postgres は数えるのとロックを一緒にできない）
        $others = Operator::query()->where('role', 'owner')->whereNull('disabled_at')->whereKeyNot($operator->id)->lockForUpdate()->pluck('id')->all();
        $others = count($others);

        if ($operator->role === 'owner' && $others === 0) {
            throw new AccessRuleException('このメンバーは最後の有効なオーナーのため、スタッフへの変更や停止はできません（先にほかのメンバーをオーナーにしてください）');
        }
    }
}
