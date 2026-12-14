<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups;

use App\Core\Event\EventStore;
use App\Core\Party\Models\CustomerAccount;
use App\Core\Plugin\Services\ShopNoticeRequests;
use Carbon\CarbonImmutable;
use EcSugar\PluginMemberGroups\Models\Group;
use EcSugar\PluginMemberGroups\Models\GroupApplication;
use EcSugar\PluginMemberGroups\Models\GroupMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 法人・卸のお申し込み（ADR 0114 の 5）。会員がマイページから送り（apply）、店が承認してグループに入れる（approve。お金の段階）か、お断りする（decline）。
 *
 * - 書き込みは EventStore::lock() → 行のロック → 同じトランザクションでイベント（member_group.applied・application_approved・application_declined）。
 *   中身は申し込みの ID（集約）・台帳の ID・グループの印だけで、会社名などは入れない（ADR 0010）
 * - 1 人の審査待ちは 1 件（会員の台帳の行のロックの中で数え、部分の一意の索引でも守る）。グループに入っている会員は申し込めない。お断りの後はもう一度申し込める
 * - 承認とグループに入れる（Groups::join）は同じトランザクション。審査待ちでない・グループが無い・会員でなくなった・もうグループにいる は断る
 * - 申し込みが届いたら、核の店への通知の口（ShopNoticeRequests）で「法人・卸のお申し込み」を出す（受ける App が店に知らせる。文に会社名は載らない）
 */
final class Applications
{
    /** 店への通知の種類（MemberGroupsServiceProvider が宣言する） */
    public const string NOTICE = MemberGroupsServiceProvider::PLUGIN.'.applied';

    public function __construct(
        private readonly EventStore $events,
        private readonly Groups $groups,
        private readonly ShopNoticeRequests $notices,
    ) {}

    /**
     * 会員の今のお申し込み（審査待ちがあればそれ、無ければいちばん新しいもの。無ければ null）
     */
    public function latest(string $accountId): ?GroupApplication
    {
        return GroupApplication::query()->where('customer_account_id', $accountId)
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * 会員がグループに入っているか（会員でなくなった台帳の行は数えない。Groups::groupOf と同じ）
     */
    public function inGroup(string $accountId): bool
    {
        return $this->groups->groupOf($accountId) !== null;
    }

    /**
     * 申し込む。形が違う・もう審査待ちがある・グループに入っている・会員でない は ValidationException（欄の名前で）
     */
    public function apply(string $accountId, ApplicationInput $input): GroupApplication
    {
        return DB::transaction(function () use ($accountId, $input): GroupApplication {
            $this->events->lock();
            // 同じ会員の申し込みを並べない（台帳の行のロックの中で、審査待ちとグループを見る）
            $account = CustomerAccount::query()->whereKey($accountId)->lockForUpdate()->first();

            if ($account === null || ! self::eligible($account)) {
                throw ValidationException::withMessages(['company' => '会員登録したお客さまだけがお申し込みいただけます。']);
            }

            if (GroupApplication::query()->where('customer_account_id', $accountId)->where('status', GroupApplication::PENDING)->exists()) {
                throw ValidationException::withMessages(['company' => 'お申し込みは審査中です。結果はメールでお知らせします。']);
            }

            if (GroupMember::query()->whereKey($accountId)->exists()) {
                throw ValidationException::withMessages(['company' => 'すでにお申し込み済みで、ご利用いただけます。']);
            }

            $application = GroupApplication::query()->create([
                'customer_account_id' => $accountId,
                'company' => $input->company,
                'department' => $input->department,
                'phone' => $input->phone,
                'purpose' => $input->purpose,
                'status' => GroupApplication::PENDING,
            ]);
            $this->events->append('member_group.applied', 'member_group_application', $application->id, ['customer_account_id' => $accountId], 'storefront');
            // 店への通知（受ける App を使っている店だけ。文は宣言の固定の文と件数だけ）
            $this->notices->raise(self::NOTICE, $application->id, 'storefront');

            return $application;
        });
    }

    /**
     * 承認してグループに入れる（お金の段階。単価が変わる）。断る理由は ValidationException の一言（管理画面が断りに直す）
     */
    public function approve(string $applicationId, string $groupId, string $actor): void
    {
        DB::transaction(function () use ($applicationId, $groupId, $actor): void {
            $this->events->lock();
            $application = $this->pending($applicationId);
            $group = Group::query()->whereKey($groupId)->lockForUpdate()->first() ?? throw ValidationException::withMessages(['group' => 'グループを選び直してください。']);
            $account = CustomerAccount::query()->whereKey($application->customer_account_id)->lockForUpdate()->first();

            if ($account === null || ! self::eligible($account)) {
                throw ValidationException::withMessages(['customer' => 'このお客さんは会員ではなくなりました。お断りしてください。']);
            }

            if (GroupMember::query()->whereKey($account->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['customer' => 'この会員は、もうグループに入っています。グループを変えるときは、会員の画面で移してください。']);
            }

            // 承認とグループに入れるのは同じトランザクション（どちらかだけにならない）
            $this->groups->join($account->id, $group->id, $actor);
            $application->forceFill(['status' => GroupApplication::APPROVED, 'group_id' => $group->id, 'decided_by' => $actor, 'decided_at' => CarbonImmutable::now()])->save();
            $this->events->append('member_group.application_approved', 'member_group_application', $application->id, ['customer_account_id' => $account->id, 'group' => $group->mark()], $actor);
        });
    }

    /**
     * お断りする（審査待ちでなければ断る）
     */
    public function decline(string $applicationId, string $actor): void
    {
        DB::transaction(function () use ($applicationId, $actor): void {
            $this->events->lock();
            $application = $this->pending($applicationId);
            $application->forceFill(['status' => GroupApplication::DECLINED, 'decided_by' => $actor, 'decided_at' => CarbonImmutable::now()])->save();
            $this->events->append('member_group.application_declined', 'member_group_application', $application->id, ['customer_account_id' => $application->customer_account_id], $actor);
        });
    }

    /**
     * 退会した会員のお申し込みを消す（退会と同じトランザクション。CustomerLeft。会社名などの個人情報を残さない。記録には ID しか無い）
     */
    public function forget(string $accountId): int
    {
        return GroupApplication::query()->where('customer_account_id', $accountId)->delete();
    }

    public function pendingCount(): int
    {
        return GroupApplication::query()->where('status', GroupApplication::PENDING)->count();
    }

    /**
     * 審査待ちのお申し込みを行のロックで取る（2 人が同時に承認・お断りしても、後の人はここで断られる）
     */
    private function pending(string $applicationId): GroupApplication
    {
        $application = GroupApplication::query()->whereKey(strtolower($applicationId))->lockForUpdate()->first();

        if ($application === null || $application->status !== GroupApplication::PENDING) {
            throw ValidationException::withMessages(['application' => 'このお申し込みは、もう審査が済んでいます。']);
        }

        return $application;
    }

    private static function eligible(CustomerAccount $account): bool
    {
        return $account->member_since !== null && $account->disabled_at === null && $account->merged_into_id === null;
    }
}
