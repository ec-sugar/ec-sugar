<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups\Jobs;

use App\Core\Party\Models\CustomerAccount;
use App\Models\Tenant;
use App\Storefront\View\StorefrontUrls;
use Carbon\CarbonImmutable;
use EcSugar\PluginMemberGroups\Http\ApplicationController;
use EcSugar\PluginMemberGroups\Mail\ApplicationResultMail;
use EcSugar\PluginMemberGroups\Models\GroupApplication;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * 法人・卸のお申し込みの結果のメールを 1 通送る（キュー。店の文脈は stancl/tenancy がつなぐ）。仕事に載せるのはお申し込みの ID だけで、
 * 結果は送る時の状態から、宛先は会員の台帳の暗号化された値から読む（キューにも失敗の記録にも平文のメールを残さない。ADR 0010）。
 *
 * - 取る: 審査の済んだお申し込みのうち、送った印（mailed_at）の無いものだけを 1 文の条件つきの更新で印を付けてから送る（同じ記録が 2 回届いても 1 通）
 * - 送れなかったら印を外して投げる（時間をおいてやり直す）。退会して消えたお申し込み・会員でなくなった台帳には送らない
 */
final class SendApplicationMail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 600];

    public function __construct(public readonly string $applicationId) {}

    public function handle(): void
    {
        $tenant = tenant();

        // 店の文脈の外で動いたら、黙って終わらずに失敗にする（送られないまま誰も気づけないのを防ぐ。失敗の記録は中身を伏せて残る）
        if (! $tenant instanceof Tenant) {
            throw new RuntimeException('店の文脈の外で、お申し込みの結果のメールを送ろうとした');
        }

        $claimed = GroupApplication::query()->whereKey($this->applicationId)->whereIn('status', [GroupApplication::APPROVED, GroupApplication::DECLINED])
            ->whereNull('mailed_at')->update(['mailed_at' => CarbonImmutable::now()]);
        $application = $claimed === 1 ? GroupApplication::query()->find($this->applicationId) : null;
        $account = $application === null ? null : CustomerAccount::query()->find($application->customer_account_id);
        $email = $account?->email;

        if ($application === null || $account === null || $account->member_since === null || $account->disabled_at !== null
            || ! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }

        try {
            Mail::to($email)->send(new ApplicationResultMail($application->status, (string) $tenant->getAttribute('name'), (string) StorefrontUrls::of($tenant, ApplicationController::PATH)));
        } catch (Throwable $e) {
            // 失敗の記録は例外の種類だけ（送る仕組みの例外の文には宛先が入りうる。ADR 0010）。印を外してやり直す
            Log::warning('法人・卸のお申し込みの結果のメールを送れなかった', ['application' => $application->id, 'error' => $e::class]);
            GroupApplication::query()->whereKey($application->id)->update(['mailed_at' => null]);

            throw new RuntimeException('法人・卸のお申し込みの結果のメールを送れなかった（時間をおいてやり直す）');
        }
    }
}
