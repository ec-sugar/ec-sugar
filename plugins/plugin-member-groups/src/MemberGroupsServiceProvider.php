<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups;

use App\Core\Event\Models\DomainEvent;
use App\Core\Event\Outbox\EventReceivers;
use App\Core\Party\Events\CustomerLeft;
use App\Core\Plugin\AccountLink;
use App\Core\Plugin\PluginDefinition;
use App\Core\Plugin\PluginRegistry;
use App\Core\Plugin\ShopNoticeKind;
use EcSugar\PluginMemberGroups\Http\ApplicationController;
use EcSugar\PluginMemberGroups\Jobs\SendApplicationMail;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 公式の App「会員グループ」（ADR 0114）。プラグインの登録簿に自分を登録する。
 * 表（グループ・会員・種類ごとの卸価格・グループだけの商品・法人・卸のお申し込み）は店の DB に。
 * 卸価格は核の会員の値段の口（MemberPricingHandler）で、種類の単価そのものとして渡す（その明細には値引きを重ねない。核が外す）。
 * 管理画面は、商品の画面の「会員グループ」の欄（表示する相手と種類 × グループの卸価格）と、App の画面（グループ・会員・審査待ち・卸価格の CSV）。
 * ショップはマイページの「法人・卸」（/p/member-groups/account。会員だけがお申し込みを送り、店が承認してグループに入れる）。
 * お申し込みが届いたら、核の店への通知の口（ADR 0115）で「法人・卸のお申し込み」を出す（通知を受ける App を使っている店だけ）。
 * 止めた店のオーナーは App のデータを消せる（ADR 0092。公開中のグループだけの商品が残る間は断る）
 */
final class MemberGroupsServiceProvider extends ServiceProvider
{
    public const string PLUGIN = 'member-groups';

    public function boot(PluginRegistry $plugins): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', self::PLUGIN);

        // 退会したら、その会員のお申し込み（会社名などの個人情報）を消す（退会と同じトランザクション）
        Event::listen(CustomerLeft::class, static fn (CustomerLeft $e) => app(Applications::class)->forget($e->accountId));

        // 承認・お断りの結果のメール（記録の後の仕事。2 回届いても送った印で 1 通。App を止めている間の記録は届けない）
        $this->app->make(EventReceivers::class)->on('member-groups.result-mail', ['member_group.application_approved', 'member_group.application_declined'],
            static fn (DomainEvent $event) => SendApplicationMail::dispatch($event->aggregate_id), app: self::PLUGIN);

        $plugins->register(new PluginDefinition(
            name: self::PLUGIN,
            title: '会員グループ',
            description: '法人・卸などの会員のグループを作り、グループの会員に商品の種類ごとの卸価格で販売します。グループの会員だけに表示する商品も設定できます。お客さんはマイページから法人・卸のお申し込みができ、お店が承認してグループに入れます。',
            pluginApi: 1,
            manifest: __DIR__.'/../composer.json',
            tenantMigrations: __DIR__.'/../database/migrations',
            storefrontRoutes: static function (): void {
                // お申し込みの画面は会社名などを出す・送るので、ブラウザが画面を開く時・画面のフォームから送る時だけ（ADR 0088）
                Route::get('/account', [ApplicationController::class, 'show'])->middleware('navigation-only')->name('account');
                // 送るのは、店 × 接続元で 1 分に 10 回まで（会員のログインと同じ枠）
                Route::post('/account', [ApplicationController::class, 'submit'])->middleware(['navigation-only', 'throttle:storefront-member'])->name('account.submit');
            },
            accountLink: new AccountLink(self::PLUGIN, '法人・卸', ApplicationController::PATH),
            listingPanel: new GroupListingPanel,
            adminPage: new GroupAdminPage,
            purger: new GroupDataPurger,
            memberPricing: new MemberGroupPricing,
            shopNotices: [
                new ShopNoticeKind(self::PLUGIN, 'applied',
                    label: '法人・卸のお申し込みが届いたら通知する',
                    subject: '法人・卸のお申し込みが届きました',
                    help: 'お客さんがマイページから法人・卸のお申し込みを送った時に通知します（App「会員グループ」）。会社名などのお申し込みの中身は載せません。',
                    countLabel: '審査待ちのお申し込み',
                    count: static fn (): int => app(Applications::class)->pendingCount()),
            ],
        ));
    }
}
