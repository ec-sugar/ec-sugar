<?php

declare(strict_types=1);

namespace App\Admin\Http\Controllers\Auth;

use App\Admin\Models\Operator;
use App\Admin\Services\AuditLog;
use App\Admin\Services\InvitationUnavailableException;
use App\Admin\Services\ShopInvitations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * 店の人の招待を受ける（ADR 0116）。リンク（/invite#合い言葉）を開いた画面から呼ぶ。合い言葉は本文で受け、URL に載せない。
 *
 * 1. POST /auth/invitation         合い言葉を確かめ、店の名前・権限・名前が要るか（アカウントが無いか）を返す
 * 2. POST /auth/invitation/accept  受ける。アカウントが無ければ店の人を作って、パスキーの登録の合い言葉を返す（画面は今の登録の流れへ）
 *
 * ログインしていなくても呼べる（public）。ログイン中なら、招待のアドレスがそのアカウントのときだけ受ける
 */
final class InvitationController
{
    public function __construct(
        private readonly ShopInvitations $invitations,
        private readonly AuditLog $audit,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:64']]);
        $invitation = $this->invitations->find($data['token']);

        if ($invitation === null) {
            $this->audit->record('operator.invitation_rejected', null, ['reason' => 'invalid_or_expired'], ip: $request->ip());

            throw new InvitationUnavailableException;
        }

        return response()->json($this->invitations->describe($invitation));
    }

    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'name' => ['nullable', 'string', 'max:100'],
        ]);
        $signedIn = Auth::guard('operator')->user();

        try {
            $result = $this->invitations->accept($data['token'], $data['name'] ?? null, $signedIn instanceof Operator ? $signedIn : null, $request->ip());
        } catch (InvitationUnavailableException $e) {
            $this->audit->record('operator.invitation_rejected', null, ['reason' => 'unavailable'], ip: $request->ip());

            throw $e;
        }

        return response()->json($result);
    }
}
