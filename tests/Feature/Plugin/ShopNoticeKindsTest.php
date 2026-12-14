<?php

declare(strict_types=1);

namespace Tests\Feature\Plugin;

use App\Core\Event\Models\DomainEvent;
use App\Core\Party\Models\CustomerAccount;
use App\Core\Party\Services\CustomerAccounts;
use App\Core\Plugin\PluginDefinition;
use App\Core\Plugin\PluginRegistry;
use App\Core\Plugin\Services\PluginSettings;
use App\Core\Plugin\Services\PluginStates;
use App\Core\Plugin\Services\ShopNoticeRequests;
use App\Core\Plugin\ShopNoticeKind;
use EcSugar\PluginMemberGroups\ApplicationInput;
use EcSugar\PluginMemberGroups\Applications;
use EcSugar\PluginShopNotify\Jobs\SendShopNotice;
use EcSugar\PluginShopNotify\Mail\ShopNoticeMail;
use EcSugar\PluginShopNotify\Models\ShopNotice;
use EcSugar\PluginShopNotify\ShopNotices;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Support\OperatorSession;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * 店への通知の汎用の口（ADR 0115）。App が通知の種類を宣言し（ShopNoticeKind）、核の ShopNoticeRequests で出し、通知を受ける App（店への通知）が
 * 種類ごとの切り替えで Slack か店のメールへ送る。宣言の形の誤りを断る・ほかの App の名前を名乗れない・止めた App には届かない・
 * 切り替えを切ると送らない・文は宣言の固定の文と件数とリンクだけ（個人情報が入らない）
 */
final class ShopNoticeKindsTest extends TestCase
{
    use DatabaseTruncation;
    use OperatorSession;
    use WithTenants;

    private const string KIND = 'member-groups.applied';

    private const string SLACK = 'https://hooks.slack.com/services/T0TEST/B0TEST/secretpart';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Cache::store()->flush();
        Mail::fake();
        Http::preventStrayRequests();
        $this->configureAdminHost();
        $this->tenant('snk', 'みどり<&>雑貨');
        $this->inside('snk', function (): void {
            app(PluginStates::class)->set('shop-notify', true, 'test');
            app(PluginStates::class)->set('member-groups', true, 'test');
            app(PluginSettings::class)->update('shop-notify', ['slack_webhook_url' => self::SLACK, 'mail_to' => 'owner@example.com', 'on_paid' => true], 'test');
        });
    }

    protected function tearDown(): void
    {
        $this->deleteTenants();
        parent::tearDown();
    }

    public function test_the_declaration_refuses_wrong_shapes_and_names_of_other_apps(): void
    {
        // 名前の形・長さ・改行・件数の組
        foreach ([
            static fn () => new ShopNoticeKind('member-groups', 'Applied', 'a', 'b', 'c'),
            static fn () => new ShopNoticeKind('member-groups', 'a.b', 'a', 'b', 'c'),
            static fn () => new ShopNoticeKind('Member', 'applied', 'a', 'b', 'c'),
            static fn () => new ShopNoticeKind('member-groups', str_repeat('a', 25), 'a', 'b', 'c'),
            static fn () => new ShopNoticeKind('member-groups', 'applied', str_repeat('あ', 41), 'b', 'c'),
            static fn () => new ShopNoticeKind('member-groups', 'applied', 'a', "件名\n別の見出し", 'c'),
            static fn () => new ShopNoticeKind('member-groups', 'applied', 'a', 'b', ''),
            static fn () => new ShopNoticeKind('member-groups', 'applied', 'a', 'b', 'c', countLabel: '件数'),
            static fn () => new ShopNoticeKind('member-groups', 'applied', 'a', 'b', 'c', count: static fn (): int => 1),
        ] as $i => $make) {
            $this->assertRefused($make, "形 {$i}");
        }

        $this->assertSame('member-groups.applied', (new ShopNoticeKind('member-groups', 'applied', 'a', 'b', 'c'))->name());

        // 登録簿: ほかの App の名前の種類は名乗れない・6 個は多い・同じ種類が 2 つ
        $registry = new PluginRegistry;
        $kind = static fn (string $plugin, string $key): ShopNoticeKind => new ShopNoticeKind($plugin, $key, '通知する', '届きました', '説明');
        $this->assertRefused(fn () => $registry->register(new PluginDefinition('notice-a', 'A', 'A', 1, shopNotices: [$kind('member-groups', 'applied')])), 'ほかの App の名前');
        $this->assertRefused(fn () => $registry->register(new PluginDefinition('notice-b', 'B', 'B', 1, shopNotices: array_map(static fn (int $n) => $kind('notice-b', "k{$n}"), range(1, 6)))), '6 個');
        $this->assertRefused(fn () => $registry->register(new PluginDefinition('notice-c', 'C', 'C', 1, shopNotices: [$kind('notice-c', 'k'), $kind('notice-c', 'k')])), '同じ種類');
        $this->assertFalse($registry->has('notice-a') || $registry->has('notice-b') || $registry->has('notice-c'));

        // 正しい宣言は通り、通知を受ける App の設定にだけ切り替えが足される（既定は通知する）
        $registry->register(new PluginDefinition('notice-d', 'D', 'D', 1, shopNotices: [$kind('notice-d', 'arrived')]));
        $registry->register(new PluginDefinition('notice-r', 'R', 'R', 1, receivesShopNotices: true));
        $this->assertSame(['notice-d.arrived'], array_keys($registry->shopNoticeKinds()));
        $toggle = $registry->settingsOf('notice-r')[$kind('notice-d', 'arrived')->settingKey()];
        $this->assertSame(['type' => 'toggle', 'label' => '通知する', 'help' => '説明', 'required' => false, 'secret' => false, 'default' => true], $toggle->toArray());
        $this->assertSame([], $registry->settingsOf('notice-d'));
    }

    public function test_raising_refuses_unknown_kinds_and_does_nothing_unless_both_apps_are_on(): void
    {
        $this->inside('snk', function (): void {
            $requests = app(ShopNoticeRequests::class);
            $ref = strtolower((string) Str::ulid());

            $this->assertRefused(fn () => $requests->raise('member-groups.unknown', $ref), '宣言していない種類');
            $this->assertRefused(fn () => $requests->raise('nobody.applied', $ref), '入っていない App');
            $this->assertRefused(fn () => $requests->raise(self::KIND, 'not-a-ulid'), 'ID の形');

            // どちらかの App を止めていれば記録を残さない
            app(PluginStates::class)->set('member-groups', false, 'test');
            $this->assertFalse($requests->raise(self::KIND, $ref));
            app(PluginStates::class)->set('member-groups', true, 'test');
            app(PluginStates::class)->set('shop-notify', false, 'test');
            $this->assertFalse($requests->raise(self::KIND, $ref));
            $this->assertSame(0, DomainEvent::query()->where('type', ShopNoticeRequests::TYPE)->count());

            app(PluginStates::class)->set('shop-notify', true, 'test');
            $this->assertTrue($requests->raise(self::KIND, $ref, 'storefront'));
            $event = DomainEvent::query()->where('type', ShopNoticeRequests::TYPE)->sole();
            $this->assertSame(['shop_notice', $ref, ['kind' => self::KIND]], [$event->aggregate_type, $event->aggregate_id, $event->payload]);
        });
    }

    public function test_an_application_is_told_to_slack_and_mail_once_with_only_the_fixed_text_the_count_and_the_link(): void
    {
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        $id = $this->apply('buyer@example.com', '株式会社<!channel>ひみつ');

        // Slack: 決まった宛先へ 1 回。件名の店の名前の特別な文字は逃がし、会社名・メールは載せない
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $text = (string) $request['text'];
            $this->assertSame(self::SLACK, $request->url());
            $this->assertStringContainsString('[みどり&lt;&amp;&gt;雑貨] 法人・卸のお申し込みが届きました', $text);
            $this->assertStringContainsString('審査待ちのお申し込み: 1 件', $text);
            $this->assertStringContainsString('/tenants/snk/apps/member-groups|管理画面で見る>', $text);
            $this->assertStringNotContainsString('ひみつ', $text);
            $this->assertStringNotContainsString('channel', $text);
            $this->assertStringNotContainsString('buyer@', $text);

            return true;
        });

        // メールも 1 通。同じ相手の ID でもう一度送っても宛先ごとに 1 回だけ
        Mail::assertSent(ShopNoticeMail::class, 1);
        $this->inside('snk', fn () => (new SendShopNotice(self::KIND, $id, $id))->handle(app(ShopNotices::class)));
        Mail::assertSent(ShopNoticeMail::class, 1);
        Http::assertSentCount(1);

        $this->inside('snk', function () use ($id): void {
            $rows = ShopNotice::query()->where('kind', self::KIND)->orderBy('channel')->get();
            $this->assertSame(['mail', 'slack'], $rows->pluck('channel')->all());
            $this->assertSame([$id], $rows->pluck('dedupe_key')->unique()->values()->all());
            // 記録の中身にも個人情報は無い（宣言の文・件数・リンクだけ）
            $this->assertSame(['count', 'count_label', 'link', 'subject'], collect($rows->first()->facts)->keys()->sort()->values()->all());
            $this->assertStringNotContainsString('ひみつ', json_encode($rows->pluck('facts')->all(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        });

        // 店への通知の App の画面には、種類の名前（件名）と通知した時の件数
        $this->enrolledOperator();
        $list = $this->send('GET', '/api/tenants/snk/apps/shop-notify/records')->assertOk();
        $this->assertSame('法人・卸のお申し込みが届きました', $list->json('rows.0.cells.kind'));
        $row = $list->json('rows.0.id');
        $facts = $this->send('GET', "/api/tenants/snk/apps/shop-notify/records/{$row}")->assertOk()->collect('record.facts')->keyBy('label');
        $this->assertSame(1, $facts['審査待ちのお申し込み（通知した時）']['value']);

        // 設定の画面に、宣言された種類の切り替えが並ぶ（既定は通知する）
        $notify = $this->send('GET', '/api/tenants/snk/plugins')->assertOk()->collect('plugins')->firstWhere('name', 'shop-notify');
        $key = app(PluginRegistry::class)->shopNoticeKinds()[self::KIND]->settingKey();
        $this->assertSame('法人・卸のお申し込みが届いたら通知する', $notify['settings']['schema'][$key]['label']);
        $this->assertTrue($notify['settings']['values'][$key]);
        // 宣言した App（会員グループ）の設定には、通知の切り替えを足さない（自分の欄だけ）
        $groups = $this->send('GET', '/api/tenants/snk/plugins')->assertOk()->collect('plugins')->firstWhere('name', 'member-groups');
        $schema = $groups['settings']['schema'] ?? null;
        $this->assertIsArray($schema);
        $keys = array_keys($schema);
        sort($keys);
        $this->assertSame(['price_notice', 'wholesale_only'], $keys);
    }

    public function test_turning_the_kind_off_or_stopping_the_declaring_app_sends_nothing(): void
    {
        // 切り替えを切ると送らない（ほかの種類はそのまま）
        $key = app(PluginRegistry::class)->shopNoticeKinds()[self::KIND]->settingKey();
        $this->inside('snk', fn () => app(PluginSettings::class)->update('shop-notify', [$key => false], 'test'));
        $this->apply('first@example.com', '一つ目の会社');
        Mail::assertNotSent(ShopNoticeMail::class);
        Http::assertNothingSent();

        // 宣言した App を記録の後に止めた: 届いた時・送る時に確かめて送らない
        $this->inside('snk', fn () => app(PluginSettings::class)->update('shop-notify', [$key => true], 'test'));
        $ref = $this->inside('snk', function (): string {
            $ref = strtolower((string) Str::ulid());
            app(PluginStates::class)->set('member-groups', false, 'test');
            (new SendShopNotice(self::KIND, $ref, $ref))->handle(app(ShopNotices::class));

            return $ref;
        });
        Mail::assertNotSent(ShopNoticeMail::class);
        $this->inside('snk', fn () => $this->assertSame(0, ShopNotice::query()->where('dedupe_key', $ref)->whereIn('status', ['sent', 'pending'])->count()));

        // 知らない種類の仕事は何もしない（宣言の外の種類を名乗れない）
        $this->inside('snk', function () use ($ref): void {
            app(PluginStates::class)->set('member-groups', true, 'test');
            (new SendShopNotice('member-groups.forged', $ref, $ref))->handle(app(ShopNotices::class));
        });
        Mail::assertNotSent(ShopNoticeMail::class);
    }

    // --- 補助 ---

    private function assertRefused(\Closure $call, string $what): void
    {
        try {
            $call();
            $this->fail("断らなかった: {$what}");
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * 会員を作り、お申し込みを 1 つ送る（本物の流れ。コミットの後に店への通知の受け手へ届く）
     */
    private function apply(string $email, string $company): string
    {
        return $this->inside('snk', function () use ($email, $company): string {
            $account = app(CustomerAccounts::class)->forEmail($email, 'test');
            CustomerAccount::query()->whereKey($account->id)->update(['member_since' => now()]);
            $input = ApplicationInput::from($company, null, null, null);
            $this->assertInstanceOf(ApplicationInput::class, $input);

            return app(Applications::class)->apply($account->id, $input)->id;
        });
    }
}
