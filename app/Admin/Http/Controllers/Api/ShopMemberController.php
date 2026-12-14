<?php

declare(strict_types=1);

namespace App\Admin\Http\Controllers\Api;

use App\Admin\Models\Operator;
use App\Admin\Models\OperatorGrant;
use App\Admin\Models\OperatorInvitation;
use App\Admin\Services\OperatorAccess;
use App\Admin\Services\OperatorShopEntries;
use App\Admin\Services\ShopInvitations;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 店の中のメンバー（ADR 0116）。その店の店のオーナー（と運営のオーナー）だけ（RequireShopOwner）。
 *
 * - 見えるのは、その店の権限の行がある人と、その店の受け付け中の招待だけ（ほかの店・運営のオーナーは出さない）
 * - 変える・外すのは、その店の権限の行だけ（ほかの店の権限・運営の役割には触れない）。最後の店のオーナーは外せない（OperatorAccess）
 * - 招待は送った・送れないの答えに、そのアドレスのアカウントがあるかを出さない
 */
final class ShopMemberController
{
    public function __construct(
        private readonly OperatorAccess $access,
        private readonly ShopInvitations $invitations,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->present($request));
    }

    /**
     * 運営の立ち入り（ADR 0116 の 4）。店のホームに出す直近 30 日
     */
    public function operatorEntries(OperatorShopEntries $entries): JsonResponse
    {
        return response()->json(['entries' => $entries->recent(self::tenantId())]);
    }

    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:strict', 'max:254'],
            'level' => ['required', 'string', 'in:read,operate,money,owner'],
        ], [], ['email' => 'メールアドレス', 'level' => '権限']);

        $this->invitations->invite(self::tenantId(), $data['email'], $data['level'], self::me($request), $request->ip());

        return response()->json($this->present($request), 201);
    }

    public function revokeInvitation(Request $request, string $invitationId): JsonResponse
    {
        $this->invitations->revoke(self::tenantId(), $invitationId, self::me($request), $request->ip());

        return response()->json($this->present($request));
    }

    public function update(Request $request, string $operatorId): JsonResponse
    {
        $data = $request->validate(['level' => ['required', 'string', 'in:read,operate,money,owner']], [], ['level' => '権限']);
        $member = $this->member($operatorId);
        $this->access->grant($member, self::tenantId(), $data['level'], self::me($request)->actor(), self::me($request), $request->ip());

        return response()->json($this->present($request));
    }

    public function destroy(Request $request, string $operatorId): JsonResponse
    {
        $member = $this->member($operatorId);
        $this->access->grant($member, self::tenantId(), null, self::me($request)->actor(), self::me($request), $request->ip());

        return response()->json($this->present($request));
    }

    /**
     * この店の権限の行がある人だけ（無い人は、ほかの店の人でも運営のオーナーでも 404）
     */
    private function member(string $operatorId): Operator
    {
        $has = OperatorGrant::query()->where('operator_id', $operatorId)->where('tenant_id', self::tenantId())->exists();
        $member = $has ? Operator::query()->find($operatorId) : null;
        // 運営のオーナーは全部の店を持ち、店の権限の行に頼らない（行が残っていても、店の画面からは触れさせない。見直しの低 3）
        abort_unless($member instanceof Operator && ! $member->isOperatorOwner(), 404);

        return $member;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Request $request): array
    {
        $tenantId = self::tenantId();
        $grants = OperatorGrant::query()->where('tenant_id', $tenantId)->get()->keyBy('operator_id');
        $me = self::me($request);

        return [
            // 運営のスタッフ（制作会社の担当者など）は、ほかの店でも動く人なので、メールと最後のログインを店の側に見せない（見直しの低 3）
            'members' => Operator::query()->whereKey($grants->keys()->all())->orderBy('created_at')->get()
                ->reject(static fn (Operator $o): bool => $o->isOperatorOwner())
                ->map(static fn (Operator $o): array => [
                    'id' => $o->id,
                    'name' => $o->name,
                    'email' => $o->isShopPerson() || $o->id === $me->id ? $o->email : null,
                    'kind' => $o->kind,
                    'level' => ($grant = $grants->get($o->id)) instanceof OperatorGrant && $grant->owner ? 'owner' : $grant?->level,
                    'active' => $o->isActive(),
                    'last_login_at' => $o->isShopPerson() || $o->id === $me->id ? $o->last_login_at?->toIso8601String() : null,
                    'me' => $o->id === $me->id,
                ])->values(),
            'invitations' => OperatorInvitation::query()->where('tenant_id', $tenantId)->whereNull('accepted_at')->whereNull('revoked_at')
                ->where('expires_at', '>', CarbonImmutable::now())->orderBy('created_at')->get()->map(static fn (OperatorInvitation $i): array => [
                    'id' => $i->id,
                    'email' => $i->email,
                    'level' => $i->level,
                    'expires_at' => $i->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
                    // 誰が送ったか（止めた・外した人の招待を見つけて取り消せるように。見直しの中 1）
                    'invited_by' => $i->invited_by === null ? null : Operator::query()->whereKey($i->invited_by)->value('name'),
                ])->values(),
        ];
    }

    private static function tenantId(): string
    {
        return (string) tenant()?->getTenantKey();
    }

    private static function me(Request $request): Operator
    {
        $operator = $request->user('operator');
        assert($operator instanceof Operator);

        return $operator;
    }
}
