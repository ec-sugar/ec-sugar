<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups\Http;

use App\Core\Party\Models\CustomerAccount;
use App\Storefront\Members\Member;
use App\Storefront\Members\MemberPage;
use App\Storefront\View\StorefrontView;
use EcSugar\PluginMemberGroups\ApplicationInput;
use EcSugar\PluginMemberGroups\Applications;
use EcSugar\PluginMemberGroups\Models\GroupApplication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * マイページの「法人・卸」（会員だけ。JavaScript を使わないフォーム）。お申し込みの欄・審査中の内容・ご利用中の案内のどれかを出す。
 * 会員でなければログインへ送り、戻り先をこの画面にする。お客さんにはグループの名前を見せない（入れるグループは店が承認の時に決める）
 */
final class ApplicationController
{
    public const string PATH = '/p/member-groups/account';

    public function __construct(
        private readonly StorefrontView $view,
        private readonly Applications $applications,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $member = $this->member($request);

        if ($member === null) {
            return redirect()->route('storefront.account.login', ['return' => self::PATH]);
        }

        $latest = $this->applications->latest($member->id);
        $state = match (true) {
            $this->applications->inGroup($member->id) => 'active',
            $latest?->status === GroupApplication::PENDING => 'pending',
            default => 'form',
        };
        $old = (array) $request->session()->getOldInput();

        return MemberPage::private($this->view->renderApp('member-groups::account', [
            'state' => $state,
            // 審査中の内容（本人のものだけ。会社名などはこの画面とお店の管理画面にだけ出す）
            'application' => $state === 'pending' ? [
                'company' => $latest->company,
                'department' => $latest->department,
                'phone' => $latest->phone,
                'purpose' => $latest->purpose,
                'at' => $latest->created_at?->setTimezone('Asia/Tokyo')->format('Y/m/d H:i'),
            ] : null,
            'declined' => $state === 'form' && $latest?->status === GroupApplication::DECLINED,
            'old' => [
                'company' => self::cut($old['company'] ?? null, ApplicationInput::COMPANY_MAX),
                'department' => self::cut($old['department'] ?? null, ApplicationInput::DEPARTMENT_MAX),
                'phone' => self::cut($old['phone'] ?? null, 20),
                'purpose' => self::cut($old['purpose'] ?? null, ApplicationInput::PURPOSE_MAX),
            ],
            'limits' => ['company' => ApplicationInput::COMPANY_MAX, 'department' => ApplicationInput::DEPARTMENT_MAX, 'purpose' => ApplicationInput::PURPOSE_MAX],
        ]));
    }

    public function submit(Request $request): RedirectResponse
    {
        $member = $this->member($request);

        if ($member === null) {
            return redirect()->route('storefront.account.login', ['return' => self::PATH]);
        }

        $input = ApplicationInput::from($request->input('company'), $request->input('department'), $request->input('phone'), $request->input('purpose'));
        $kept = $request->only(['company', 'department', 'phone', 'purpose']);

        if (is_array($input)) {
            return redirect(self::PATH)->withErrors($input)->withInput($kept);
        }

        try {
            $this->applications->apply($member->id, $input);
        } catch (ValidationException $refused) {
            return redirect(self::PATH)->with('cart_error', (string) collect($refused->errors())->flatten()->first());
        }

        return redirect(self::PATH)->with('cart_message', 'お申し込みを受け付けました。お店で確認した後、結果をメールでお知らせします。');
    }

    private function member(Request $request): ?CustomerAccount
    {
        $member = $request->user('customer');

        return $member instanceof Member && $member->belongsHere() ? $member->account : null;
    }

    private static function cut(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr($value, 0, $max) : '';
    }
}
