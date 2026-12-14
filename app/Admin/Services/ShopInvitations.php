<?php

declare(strict_types=1);

namespace App\Admin\Services;

use App\Admin\Mail\OperatorInvitationMail;
use App\Admin\Models\Operator;
use App\Admin\Models\OperatorGrant;
use App\Admin\Models\OperatorInvitation;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;

/**
 * 店の人の招待（ADR 0116）。店のオーナー（と運営のオーナー）が、メールアドレスと権限を決めて送る。
 *
 * - 受けた人にアカウントが無ければ、店の人（種類 shop）を作って権限を与え、パスキーの登録の流れ（OperatorEnrollments）へつなぐ
 * - アカウントがあれば、その人の権限を足すだけ（下げない）。止めたアカウントには使わせない
 * - 招待した側には、そのアドレスのアカウントがあるかを見せない（送った・送れないの答えはどちらでも同じ）
 * - リンクの合い言葉は 1 回だけ・期限つき。DB には SHA-256 だけ。メールは暗号化してキューに積む
 * - 店ごとに受け付け中は 20 件・1 日 30 件まで（招待をメールを送らせる道具にさせない）
 */
final class ShopInvitations
{
    public const int MAX_PENDING = 20;

    public const int MAX_PER_DAY = 30;

    /** 画面とメールに出す権限の名前 */
    public const array LEVEL_LABELS = ['read' => '閲覧', 'operate' => '運用', 'money' => '会計', 'owner' => '店のオーナー'];

    public function __construct(
        private readonly AuditLog $audit,
        private readonly OperatorAccess $access,
        private readonly OperatorEnrollments $enrollments,
    ) {}

    /**
     * @param  Operator|null  $by  招待した人。null は仕組みが出す招待（店を作った時の最初の店のオーナー。ADR 0117）
     */
    public function invite(string $tenantId, string $email, string $level, ?Operator $by, ?string $ip = null): OperatorInvitation
    {
        if (! array_key_exists($level, OperatorAccess::GRANTS)) {
            throw new AccessRuleException('権限は read・operate・money・owner のどれかです');
        }

        $email = Operator::normalizeEmail($email);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('メールアドレスの形式が不正です');
        }

        $token = bin2hex(random_bytes(32));
        $now = CarbonImmutable::now();

        $invitation = DB::connection((new OperatorInvitation)->getConnectionName())->transaction(function () use ($tenantId, $email, $level, $by, $token, $now): OperatorInvitation {
            // 同じ店の招待を数える間、店の行を押さえる（2 つ同時に送って上限を越えない）
            Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            $index = Operator::emailIndex($email);

            // 同じアドレスへの受け付け中の招待は、新しい招待で取り消す（古いリンクを生かしておかない）
            OperatorInvitation::query()->where('tenant_id', $tenantId)->where('email_index', $index)->whereNull('accepted_at')->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'updated_at' => $now]);

            $pending = OperatorInvitation::query()->where('tenant_id', $tenantId)->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', $now)->count();

            if ($pending >= self::MAX_PENDING) {
                throw new AccessRuleException('受け付け中の招待が多すぎます（'.self::MAX_PENDING.' 件まで）。使われていない招待を取り消してから送ってください');
            }

            if (OperatorInvitation::query()->where('tenant_id', $tenantId)->where('created_at', '>', $now->subDay())->count() >= self::MAX_PER_DAY) {
                throw new AccessRuleException('今日はこれ以上招待を送れません（1 日 '.self::MAX_PER_DAY.' 件まで）。明日もう一度お試しください');
            }

            return OperatorInvitation::create([
                'tenant_id' => $tenantId,
                'email' => $email,
                'email_index' => $index,
                'level' => $level,
                'token_hash' => hash('sha256', $token),
                'invited_by' => $by?->id,
                'expires_at' => $now->addHours((int) config('admin.invitation_hours')),
            ]);
        });

        // 記録にはアドレスを残さない（招待の ID から引ける。ADR 0112）
        $this->audit->record('operator.invitation_sent', $by, ['invitation' => $invitation->id, 'level' => $level], tenantId: $tenantId, ip: $ip);

        $mail = new OperatorInvitationMail(
            shopName: (string) Tenant::query()->whereKey($tenantId)->value('name'),
            inviterName: $by?->name,
            levelLabel: self::LEVEL_LABELS[$level],
            link: config('admin.url').'/invite#'.$token,
            expiresAt: $invitation->expires_at,
        );
        // 店の文脈の外で積む（店の設定〔デモの店の送らない設定など〕に結び付けない。招待は運営のメール。見直しの低 5）
        tenancy()->central(static fn () => Mail::to($email)->queue($mail));

        return $invitation;
    }

    public function revoke(string $tenantId, string $invitationId, Operator $by, ?string $ip = null): void
    {
        DB::connection((new OperatorInvitation)->getConnectionName())->transaction(function () use ($tenantId, $invitationId, $by, $ip): void {
            $invitation = OperatorInvitation::query()->where('tenant_id', $tenantId)->whereKey($invitationId)->lockForUpdate()->first();

            if ($invitation === null || ! $invitation->isPending()) {
                throw (new ModelNotFoundException)->setModel(OperatorInvitation::class, [$invitationId]);
            }

            $invitation->forceFill(['revoked_at' => CarbonImmutable::now()])->save();
            $this->audit->record('operator.invitation_revoked', $by, ['invitation' => $invitation->id], tenantId: $tenantId, ip: $ip);
        });
    }

    /**
     * 受け付け中の招待をリンクの合い言葉から探す（読むだけ）
     */
    public function find(string $token): ?OperatorInvitation
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            return null;
        }

        $invitation = OperatorInvitation::query()->where('token_hash', hash('sha256', $token))->first();

        return $invitation !== null && $invitation->isPending() ? $invitation : null;
    }

    /**
     * 受ける画面に出すこと（招待を受ける本人に。アカウントがあるかは本人には見せてよい: リンクはそのアドレスに届いている）
     *
     * @return array{shop: string, level: string, level_label: string, needs_name: bool, expires_at: string}
     */
    public function describe(OperatorInvitation $invitation): array
    {
        return [
            'shop' => (string) Tenant::query()->whereKey($invitation->tenant_id)->value('name'),
            'level' => $invitation->level,
            'level_label' => self::LEVEL_LABELS[$invitation->level],
            'needs_name' => ! Operator::query()->where('email_index', $invitation->email_index)->exists(),
            'expires_at' => $invitation->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * 招待を受ける。アカウントが無ければ店の人を作ってパスキーの登録へ（enroll と登録の合い言葉）、
     * あれば権限を足して、ログインしていなければログインへ（login）、ログイン中なら済み（done）
     *
     * @return array{next: 'enroll'|'login'|'done', enrollment_token?: string, tenant: string}
     *
     * @throws InvitationUnavailableException 使えない招待（無い・切れた・使った・取り消した・止めたアカウント）
     * @throws AccessRuleException ほかのアカウントでログイン中・名前が要るのに無い
     */
    public function accept(string $token, ?string $name, ?Operator $signedIn, ?string $ip = null): array
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            throw new InvitationUnavailableException;
        }

        return DB::connection((new OperatorInvitation)->getConnectionName())->transaction(function () use ($token, $name, $signedIn, $ip): array {
            $invitation = OperatorInvitation::query()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();

            if ($invitation === null || ! $invitation->isPending()) {
                throw new InvitationUnavailableException;
            }

            // 招待した人が今も有効な、その店の店のオーナーか（止めた・外した人が出しておいた招待で戻らせない。見直しの中 1）。
            // 送った人の無い招待（仕組みが出すもの）はそのまま
            if ($invitation->invited_by !== null) {
                $inviter = Operator::query()->find($invitation->invited_by);

                if ($inviter === null || ! $inviter->isActive() || ! $this->access->ownsShop($inviter, $invitation->tenant_id)) {
                    throw new InvitationUnavailableException;
                }
            }

            $account = Operator::query()->where('email_index', $invitation->email_index)->lockForUpdate()->first();

            if ($signedIn !== null && $account?->id !== $signedIn->id) {
                throw new AccessRuleException('この招待は、ログイン中のアカウントとは別のメールアドレスあてです。ログアウトしてから、もう一度リンクを開いてください');
            }

            $by = 'invitation:'.$invitation->id;

            if ($account !== null) {
                // 運営のアカウントあての招待は、決めた接続元からしか受けられない（入口を開いた形でも。ADR 0119）
                if (! $account->isActive() || ! AdminEntrance::allows($account, $ip)) {
                    throw new InvitationUnavailableException;
                }

                $this->raise($account, $invitation, $by, $ip);
                $result = ['next' => $signedIn !== null ? 'done' : 'login', 'tenant' => $invitation->tenant_id];

                // 招待で作ったのにパスキーを登録しそこねた店の人は、受け直した時に登録のリンクを出し直す（見直しの低 6）
                if ($signedIn === null && $account->isShopPerson() && ! $account->passkeys()->exists()) {
                    $result = ['next' => 'enroll', 'enrollment_token' => $this->enrollments->issue($account, $by)['token'], 'tenant' => $invitation->tenant_id];
                }
            } else {
                $name = trim((string) $name);

                // 制御文字と、並びを入れ替える・見えない文字（Cf）を断る。正しくない UTF-8 も（preg_match が false）
                if ($name === '' || mb_strlen($name) > 100 || preg_match('/[\p{Cc}\p{Cf}]/u', $name) !== 0) {
                    throw new AccessRuleException('お名前を 1〜100 文字で入力してください');
                }

                $account = new Operator(['name' => $name, 'email' => $invitation->email]);
                $account->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
                $this->audit->record('operator.created', $account, ['by' => $by, 'role' => 'staff', 'kind' => Operator::KIND_SHOP], tenantId: $invitation->tenant_id, ip: $ip);
                $this->access->grant($account, $invitation->tenant_id, $invitation->level, $by, $account, $ip);
                $result = ['next' => 'enroll', 'enrollment_token' => $this->enrollments->issue($account, $by)['token'], 'tenant' => $invitation->tenant_id];
            }

            $invitation->forceFill(['accepted_at' => CarbonImmutable::now(), 'accepted_by' => $account->id])->save();
            $this->audit->record('operator.invitation_accepted', $account, ['invitation' => $invitation->id, 'next' => $result['next']], tenantId: $invitation->tenant_id, ip: $ip);

            return $result;
        });
    }

    /**
     * 今あるアカウントの権限を、招待の権限まで上げる（下げない。運営のオーナーは全部の店を持つので何もしない）
     */
    private function raise(Operator $account, OperatorInvitation $invitation, string $by, ?string $ip): void
    {
        if ($account->isOperatorOwner()) {
            return;
        }

        $grant = OperatorGrant::query()->where('operator_id', $account->id)->where('tenant_id', $invitation->tenant_id)->first();
        $current = $grant === null ? 0 : OperatorAccess::GRANTS[$grant->owner ? 'owner' : $grant->level];

        if (OperatorAccess::GRANTS[$invitation->level] > $current) {
            $this->access->grant($account, $invitation->tenant_id, $invitation->level, $by, $account, $ip);
        }
    }
}
