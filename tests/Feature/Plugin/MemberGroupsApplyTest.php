<?php

declare(strict_types=1);

namespace Tests\Feature\Plugin;

use App\Admin\Services\OperatorAccess;
use App\Core\Event\Models\DomainEvent;
use App\Core\Party\Models\CustomerAccount;
use App\Core\Plugin\AdminPage\AdminActionRefused;
use App\Core\Plugin\Services\PluginDataPurge;
use App\Core\Plugin\Services\PluginSettings;
use App\Core\Plugin\Services\PluginStates;
use App\Storefront\Members\LoginCodeMail;
use App\Storefront\Members\MemberCookie;
use EcSugar\PluginMemberGroups\ApplicationInput;
use EcSugar\PluginMemberGroups\Applications;
use EcSugar\PluginMemberGroups\GroupAdminPage;
use EcSugar\PluginMemberGroups\Groups;
use EcSugar\PluginMemberGroups\Jobs\SendApplicationMail;
use EcSugar\PluginMemberGroups\Mail\ApplicationResultMail;
use EcSugar\PluginMemberGroups\Models\Group;
use EcSugar\PluginMemberGroups\Models\GroupApplication;
use EcSugar\PluginMemberGroups\Models\GroupMember;
use EcSugar\PluginShopNotify\Mail\ShopNoticeMail;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OperatorSession;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * App「会員グループ」の法人・卸のお申し込み（ADR 0114 の 5）。マイページから会員だけが送る（ゲストはログインへ・欄の長さの境目・電話の形）・
 * 会社名などは暗号化して持ち記録に入れない・1 人の審査待ちは 1 件・店の承認（グループを選ぶ・会計の段階と直前の再確認・グループに入れるのと同じトランザクション）と
 * お断り・結果のメール（グループの名前を載せない）・2 人が同時に審査しても 1 回だけ・ほかの店・店への通知（会社名を載せない）・退会とデータを消す
 */
final class MemberGroupsApplyTest extends TestCase
{
    use DatabaseTruncation;
    use OperatorSession;
    use WithTenants;

    private const string APP = 'member-groups';

    private const string BASE = '/api/tenants/mgp/apps/member-groups';

    private const string PAGE = '/p/member-groups/account';

    private ?string $member = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Cache::store()->flush();
        Mail::fake();
        Http::preventStrayRequests();
        $this->configureAdminHost();
        $this->tenant('mgp', '卸のかくざとう');
        $this->tenant('mgq', 'ほかの店');
        $this->inside('mgp', fn () => app(PluginStates::class)->set(self::APP, true, 'test'));
    }

    protected function tearDown(): void
    {
        $this->deleteTenants();
        parent::tearDown();
    }

    public function test_only_a_member_can_send_an_application_from_the_member_page_and_the_fields_are_checked_at_the_limits(): void
    {
        // ゲストはログインへ（戻り先はこの画面）。送るのも同じ
        $this->shop('GET', self::PAGE)->assertRedirect('http://mgp.localhost/account/login?return=%2Fp%2Fmember-groups%2Faccount');
        $this->shop('POST', self::PAGE, ['company' => '株式会社テスト'])->assertRedirect('http://mgp.localhost/account/login?return=%2Fp%2Fmember-groups%2Faccount');
        $this->inside('mgp', fn () => $this->assertSame(0, GroupApplication::query()->count()));

        $accountId = $this->login('buyer@example.com');

        // マイページに入口（20 文字以内）。お申し込みの画面は残さない（no-store）・ブラウザが画面を開く時だけ（fetch は 403）
        $this->shop('GET', '/account')->assertOk()->assertSee(self::PAGE, false)->assertSee('法人・卸');
        $this->shop('GET', self::PAGE)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertSee('data-test="member-groups-company"', false)
            ->assertDontSee('卸価格');
        $this->shop('GET', self::PAGE, headers: ['Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'])->assertForbidden();

        // 境目: 会社名 101 文字・部署 101 文字・目的 501 文字・形の違う電話・空の会社名は断る（何も作らない）
        foreach ([
            ['company' => str_repeat('あ', 101)],
            ['company' => '株式会社テスト', 'department' => str_repeat('あ', 101)],
            ['company' => '株式会社テスト', 'purpose' => str_repeat('あ', 501)],
            ['company' => '株式会社テスト', 'phone' => '1234567890'],
            ['company' => '株式会社テスト', 'phone' => '03-1234'],
            ['company' => '   '],
            ['company' => "株式会社\u{202E}テスト"],
        ] as $wrong) {
            $this->shop('POST', self::PAGE, $wrong)->assertRedirect('http://mgp.localhost'.self::PAGE);
            $this->shop('GET', self::PAGE)->assertOk()->assertSee('data-test="member-groups-invalid"', false);
        }

        $this->inside('mgp', fn () => $this->assertSame(0, GroupApplication::query()->count()));

        // 境目ちょうど（100・100・500 文字）と全角の電話は通る。電話は数字だけで持つ
        $company = str_repeat('卸', 99).'社';
        $this->shop('POST', self::PAGE, ['company' => $company, 'department' => str_repeat('部', 100), 'phone' => '０３－１２３４－５６７８', 'purpose' => str_repeat('目', 500)])
            ->assertRedirect('http://mgp.localhost'.self::PAGE);
        $this->shop('GET', self::PAGE)->assertOk()->assertSee('審査中')->assertSee($company)->assertSee('0312345678')
            ->assertDontSee('data-test="member-groups-company"', false);

        $this->inside('mgp', function () use ($accountId, $company): void {
            $application = GroupApplication::query()->sole();
            $this->assertSame([$accountId, 'pending', $company, '0312345678'], [$application->customer_account_id, $application->status, $application->company, $application->phone]);

            // 会社名・部署・電話・目的は暗号化して置く（DB の値に平文が無い）
            $raw = (array) DB::table('member_groups_applications')->where('id', $application->id)->first();
            $this->assertStringNotContainsString('卸卸', (string) $raw['company']);
            $this->assertStringNotContainsString('0312345678', (string) $raw['phone']);
            $this->assertStringNotContainsString('部部', (string) $raw['department']);

            // 記録には ID だけ（会社名・電話を入れない）
            $event = DomainEvent::query()->where('type', 'member_group.applied')->sole();
            $this->assertSame(['customer_account_id' => $accountId], $event->payload);
            $this->assertSame('storefront', $event->actor);
        });

        // 審査待ちの間はもう 1 件を作らない（画面からも、本体を直に呼んでも。DB の部分の一意の索引でも）
        $this->shop('POST', self::PAGE, ['company' => '別の会社'])->assertRedirect('http://mgp.localhost'.self::PAGE);
        $this->shop('GET', self::PAGE)->assertOk()->assertSee('お申し込みは審査中です');
        $this->inside('mgp', function () use ($accountId): void {
            $this->assertSame(1, GroupApplication::query()->count());

            try {
                DB::transaction(static fn () => DB::table('member_groups_applications')->insert([
                    'id' => strtolower((string) Str::ulid()), 'customer_account_id' => $accountId, 'company' => 'x', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]));
                $this->fail('審査待ちを 2 件作れた');
            } catch (QueryException $e) {
                $this->assertSame('23505', $e->getCode());
            }
        });

        // 退会の画面に App の名前が並ぶ（「…・法人・卸のお申し込みも、あわせて解約します」）
        $this->confirmMember();
        $this->shop('GET', '/account/leave')->assertOk()->assertSee('法人・卸のお申し込みも', false);
    }

    public function test_the_shop_approves_into_a_chosen_group_at_the_money_level_and_the_member_gets_a_mail_without_the_group_name(): void
    {
        [$owner, $key] = $this->enrolledOperator();
        $accountId = $this->login('buyer@example.com');
        [$wholesale, $corporate] = $this->inside('mgp', fn (): array => [app(Groups::class)->create('卸A', 'test')->id, app(Groups::class)->create('法人B', 'test')->id]);
        $this->shop('POST', self::PAGE, ['company' => '株式会社かくざとう商店', 'department' => '仕入れ部', 'purpose' => "店で使う\n砂糖の仕入れ"]);
        $id = $this->inside('mgp', fn (): string => GroupApplication::query()->sole()->id);

        // 「審査待ち」の一覧とホームの「やること」。一覧に会社名は出さない
        $list = $this->send('GET', self::BASE.'/records?filter=applications')->assertOk();
        $list->assertJsonPath('rows.0.id', $id)->assertJsonPath('rows.0.cells.state.label', '審査待ち');
        $this->assertSame(1, $list->collect('filters')->firstWhere('key', 'applications')['count']);
        $this->assertStringNotContainsString('かくざとう商店', json_encode($list->json(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $this->inside('mgp', fn () => $this->assertSame(1, collect((new GroupAdminPage)->attention())->firstWhere('filter', 'applications')?->count));

        // 1 件の画面: 会社名などは個人情報の印つき（運用の段階から出し、閲覧の段階には隠す）。承認はグループを選ぶ欄つきでお金の印、お断りは取り消せない印
        $response = $this->send('GET', self::BASE."/records/{$id}")->assertOk();
        $record = $response->json('record');
        $facts = $response->collect('record.facts')->keyBy('label');
        $this->assertSame('株式会社かくざとう商店', $facts['会社名・屋号']['value']);
        $this->assertSame('仕入れ部', $facts['部署']['value']);
        $this->assertSame('shown', $record['personal']);
        $this->assertSame(['店で使う', '砂糖の仕入れ'], array_column(array_column($record['tables'][0]['rows'], 'cells'), 'text'));
        $actions = $response->collect('record.actions')->keyBy('key');
        $this->assertTrue($actions['approve']['money']);
        $this->assertSame([$wholesale, $corporate], array_column($actions['approve']['form']['fields'][0]['options'], 0));
        $this->assertTrue($actions['decline']['danger']);
        $this->assertFalse($actions['decline']['money']);

        // 直前の再確認の前は 423・知らないグループは断る
        $this->send('POST', self::BASE."/records/{$id}/actions/approve", ['values' => ['group' => $corporate]])->assertStatus(423);
        $this->reconfirm($owner, $key);
        $this->send('POST', self::BASE."/records/{$id}/actions/approve", ['values' => ['group' => strtolower((string) Str::ulid())]])->assertUnprocessable();
        $this->inside('mgp', fn () => $this->assertSame(0, GroupMember::query()->count()));

        $this->send('POST', self::BASE."/records/{$id}/actions/approve", ['values' => ['group' => $corporate]])->assertOk()
            ->assertJsonPath('record.facts.0.value.label', '承認した')->assertJsonPath('record.actions', []);
        // もう一度は押せない（操作が無い）
        $this->send('POST', self::BASE."/records/{$id}/actions/approve", ['values' => ['group' => $corporate]])->assertNotFound();

        $this->inside('mgp', function () use ($id, $accountId, $corporate, $owner): void {
            // 承認とグループに入れるのは同じトランザクションで、どちらの記録も残る（中身は ID と印だけ）
            $this->assertSame($corporate, GroupMember::query()->findOrFail($accountId)->group_id);
            $approved = DomainEvent::query()->where('type', 'member_group.application_approved')->sole();
            $this->assertEquals(['customer_account_id' => $accountId, 'group' => $corporate], $approved->payload);
            $this->assertSame($owner->actor(), $approved->actor);
            $this->assertSame(1, DomainEvent::query()->where('type', 'member_group.member_joined')->where('aggregate_id', $accountId)->count());
            $this->assertNotNull(GroupApplication::query()->findOrFail($id)->mailed_at);
        });

        // 結果のメール（1 通。グループの名前・会社名は載せない。差出人は店の名前）
        Mail::assertSent(ApplicationResultMail::class, 1);
        $mail = Mail::sent(ApplicationResultMail::class)->sole();
        $this->assertTrue($mail->hasTo('buyer@example.com'));
        $this->assertSame('approved', $mail->result);
        $this->assertSame('member-groups.approved', $mail->recordKind());
        $body = (string) $mail->render();
        $this->assertStringContainsString('承認しました', $body);
        $this->assertStringNotContainsString('法人B', $body.$mail->envelope()->subject);
        $this->assertStringNotContainsString('かくざとう商店', $body);
        $this->assertSame('卸のかくざとう', $mail->envelope()->from?->name);

        // 届け直し（同じ記録がもう一度届いた）でも 2 通目は送らない
        $this->inside('mgp', fn () => (new SendApplicationMail($id))->handle());
        Mail::assertSent(ApplicationResultMail::class, 1);

        // ご利用中の会員の画面は案内だけ（グループの名前は出さない）。もう申し込めない
        $this->shop('GET', self::PAGE)->assertOk()->assertSee('お申し込み済みで、ご利用いただけます')->assertDontSee('法人B')->assertDontSee('data-test="member-groups-company"', false);
        $this->shop('POST', self::PAGE, ['company' => 'また申し込む']);
        $this->inside('mgp', fn () => $this->assertSame(1, GroupApplication::query()->count()));
    }

    public function test_a_declined_member_gets_a_mail_and_may_apply_again_and_the_refusals_are_kept_out_of_the_records(): void
    {
        [$owner, $key] = $this->enrolledOperator();
        $accountId = $this->login('buyer@example.com');
        $group = $this->inside('mgp', fn (): string => app(Groups::class)->create('卸', 'test')->id);
        $this->shop('POST', self::PAGE, ['company' => '一回目の会社']);
        $first = $this->inside('mgp', fn (): string => GroupApplication::query()->sole()->id);

        // お断りは取り消せないので直前の再確認の後（会計の段階の印は無い。単価は変わらない）
        $this->send('POST', self::BASE."/records/{$first}/actions/decline")->assertStatus(423);
        $this->reconfirm($owner, $key);
        $this->send('POST', self::BASE."/records/{$first}/actions/decline")->assertOk()->assertJsonPath('record.facts.0.value.label', 'お断りした');
        $mail = Mail::sent(ApplicationResultMail::class)->sole();
        $this->assertSame('declined', $mail->result);
        $this->assertStringContainsString('今回はお受けできませんでした。', (string) $mail->render());
        $this->assertStringContainsString('詳しくはお店にお問い合わせください', (string) $mail->render());

        // お断りの後はもう一度申し込める（前回の案内つき）
        $this->shop('GET', self::PAGE)->assertOk()->assertSee('data-test="member-groups-declined"', false)->assertSee('data-test="member-groups-company"', false);
        $this->shop('POST', self::PAGE, ['company' => '二回目の会社']);
        $second = $this->inside('mgp', fn (): string => GroupApplication::query()->where('status', 'pending')->sole()->id);

        $this->inside('mgp', function () use ($first, $second, $group, $accountId): void {
            $applications = app(Applications::class);

            // 審査の済んだお申し込みは、もう承認もお断りもできない
            foreach ([fn () => $applications->approve($first, $group, 'operator:x'), fn () => $applications->decline($first, 'operator:x')] as $call) {
                $this->refused($call, 'もう審査が済んでいます');
            }

            // グループが消えた・会員でなくなった・もうグループにいる は、承認を断り何も変えない
            $this->refused(fn () => (new GroupAdminPage)->actWith($second, 'approve', ['group' => strtolower((string) Str::ulid())], 'operator:x'), 'グループを選び直してください');
            app(Groups::class)->join($accountId, $group, 'test');
            $this->refused(fn () => (new GroupAdminPage)->actWith($second, 'approve', ['group' => $group], 'operator:x'), 'もうグループに入っています');
            app(Groups::class)->leave($accountId, 'test');
            CustomerAccount::query()->whereKey($accountId)->update(['disabled_at' => now()]);
            $this->refused(fn () => (new GroupAdminPage)->actWith($second, 'approve', ['group' => $group], 'operator:x'), '会員ではなくなりました');
            $this->assertSame('pending', GroupApplication::query()->findOrFail($second)->status);
            $this->assertSame(0, DomainEvent::query()->where('type', 'member_group.application_approved')->count());

            // お断りの記録にも ID だけ
            $this->assertSame(['customer_account_id' => $accountId], DomainEvent::query()->where('type', 'member_group.application_declined')->sole()->payload);
        });
    }

    public function test_staff_at_the_read_level_do_not_see_the_company_name_and_cannot_review(): void
    {
        $this->login('buyer@example.com');
        $this->shop('POST', self::PAGE, ['company' => '株式会社かくざとう商店']);
        $id = $this->inside('mgp', function (): string {
            app(Groups::class)->create('卸', 'test');

            return GroupApplication::query()->sole()->id;
        });
        [$staff, $key] = $this->enrolledOperator('staff@example.com', 'staff');
        $access = app(OperatorAccess::class);
        $access->grant($staff, 'mgp', 'read', 'test');

        $hidden = $this->send('GET', self::BASE."/records/{$id}")->assertOk();
        $this->assertSame('hidden', $hidden->json('record.personal'));
        $this->assertStringNotContainsString('かくざとう商店', json_encode($hidden->json(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $this->reconfirm($staff, $key);
        $this->send('POST', self::BASE."/records/{$id}/actions/decline")->assertForbidden();

        // 運用の段階はお断りできるが、承認（会計の段階）はできない
        $access->grant($staff, 'mgp', 'operate', 'test');
        $group = $this->inside('mgp', fn (): string => Group::query()->sole()->id);
        $this->send('POST', self::BASE."/records/{$id}/actions/approve", ['values' => ['group' => $group]])->assertForbidden();
        $this->inside('mgp', fn () => $this->assertSame('pending', GroupApplication::query()->findOrFail($id)->status));
        $this->send('POST', self::BASE."/records/{$id}/actions/decline")->assertOk();
    }

    public function test_two_reviews_at_once_take_effect_only_once_because_of_the_row_lock(): void
    {
        $accountId = $this->login('buyer@example.com');
        $this->shop('POST', self::PAGE, ['company' => '同時の会社']);

        $this->inside('mgp', function () use ($accountId): void {
            $group = app(Groups::class)->create('卸', 'test')->id;
            $id = GroupApplication::query()->sole()->id;

            // ほかの店の人が同じお申し込みの行を押さえている間は待つ（同じ「審査待ち」を 2 人が読んで両方が通る、が起きない）
            config(['database.connections.tenant_other' => config('database.connections.tenant')]);
            $other = DB::connection('tenant_other');
            $other->beginTransaction();

            try {
                $other->select('SELECT id FROM member_groups_applications WHERE id = ? FOR UPDATE', [$id]);
                DB::statement("SET lock_timeout = '300ms'");

                // 最初にお申し込みの行のロックを待つ（グループを確かめる前に。待たなければ、ここで「グループを選び直して」と断られる）
                try {
                    app(Applications::class)->approve($id, strtolower((string) Str::ulid()), 'operator:a');
                    $this->fail('行のロックを待たずに進んだ');
                } catch (QueryException $e) {
                    $this->assertSame('55P03', $e->getCode());
                }
            } finally {
                $other->rollBack();
                DB::statement('SET lock_timeout = 0');
                DB::purge('tenant_other');
            }

            // 先の承認が済んだ後のお断りは断る（後の人には効かない）
            app(Applications::class)->approve($id, $group, 'operator:a');
            $this->refused(fn () => (new GroupAdminPage)->act($id, 'decline', 'operator:b'), 'もう審査が済んでいます');
            $this->assertSame('approved', GroupApplication::query()->findOrFail($id)->status);
            $this->assertSame(1, DomainEvent::query()->where('type', 'like', 'member_group.application_%')->count());
            $this->assertSame($group, GroupMember::query()->findOrFail($accountId)->group_id);
        });
    }

    public function test_another_shop_cannot_open_or_review_the_application(): void
    {
        [$owner, $key] = $this->enrolledOperator();
        $this->login('buyer@example.com');
        $this->shop('POST', self::PAGE, ['company' => '店の境目の会社']);
        $id = $this->inside('mgp', fn (): string => GroupApplication::query()->sole()->id);
        $this->inside('mgq', function (): void {
            app(PluginStates::class)->set(self::APP, true, 'test');
            app(Groups::class)->create('卸', 'test');
        });
        $this->reconfirm($owner, $key);

        $this->send('GET', "/api/tenants/mgq/apps/member-groups/records/{$id}")->assertNotFound();
        $this->send('POST', "/api/tenants/mgq/apps/member-groups/records/{$id}/actions/decline")->assertNotFound();
        $group = $this->inside('mgq', fn (): string => Group::query()->sole()->id);
        $this->send('POST', "/api/tenants/mgq/apps/member-groups/records/{$id}/actions/approve", ['values' => ['group' => $group]])->assertNotFound();
        $this->inside('mgp', fn () => $this->assertSame('pending', GroupApplication::query()->findOrFail($id)->status));

        // ほかの店のショップのマイページには、この店のお申し込みは出ない（会員の印は店ごと）
        $this->shop('GET', self::PAGE, shop: 'mgq')->assertRedirect('http://mgq.localhost/account/login?return=%2Fp%2Fmember-groups%2Faccount');
    }

    public function test_the_shop_is_notified_of_a_new_application_without_the_company_name_only_when_both_apps_are_on(): void
    {
        // 店への通知を使っていない店: 通知の記録も残らない
        $this->login('first@example.com');
        $this->shop('POST', self::PAGE, ['company' => '通知なしの会社']);
        $this->inside('mgp', fn () => $this->assertSame(0, DomainEvent::query()->where('type', 'plugin.shop_notice')->count()));

        $this->inside('mgp', function (): void {
            app(PluginStates::class)->set('shop-notify', true, 'test');
            app(PluginSettings::class)->update('shop-notify', ['mail_to' => 'owner@example.com', 'on_paid' => true], 'test');
        });
        $this->member = null;
        $this->login('second@example.com');
        $this->shop('POST', self::PAGE, ['company' => '株式会社ひみつ商事', 'phone' => '0312345678']);

        // 件名は宣言の固定の文・審査待ちの件数（2 件）・App の画面へのリンクだけ。会社名・電話・メールは載せない
        $sent = Mail::sent(ShopNoticeMail::class);
        $this->assertCount(1, $sent);
        $notice = $sent->sole();
        $this->assertTrue($notice->hasTo('owner@example.com'));
        $this->assertSame('[卸のかくざとう] 法人・卸のお申し込みが届きました', $notice->subjectLine);
        $text = implode("\n", $notice->lines);
        $this->assertStringContainsString('審査待ちのお申し込み: 2 件', $text);
        $this->assertStringContainsString('/tenants/mgp/apps/member-groups', $text);

        foreach (['ひみつ商事', '0312345678', 'second@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $text.$notice->subjectLine);
        }

        $this->assertSame('shop-notify.app', $notice->recordKind());
    }

    public function test_leaving_and_purging_remove_the_applications(): void
    {
        $accountId = $this->login('buyer@example.com');
        $this->shop('POST', self::PAGE, ['company' => '退会する会社']);
        $this->inside('mgp', fn () => $this->assertSame(1, GroupApplication::query()->count()));

        // 退会と同じトランザクションで、その会員のお申し込み（会社名など）を消す
        $this->confirmMember();
        $this->shop('POST', '/account/leave')->assertRedirect('http://mgp.localhost');
        $this->inside('mgp', function () use ($accountId): void {
            $this->assertNull(CustomerAccount::query()->findOrFail($accountId)->member_since);
            $this->assertSame(0, GroupApplication::query()->count());
            $this->assertSame(0, app(Applications::class)->pendingCount());
        });

        // App のデータを消す口でも消える
        $this->member = null;
        $this->login('other@example.com');
        $this->shop('POST', self::PAGE, ['company' => '残る会社']);
        $this->inside('mgp', function (): void {
            app(PluginStates::class)->set(self::APP, false, 'test');
            $this->assertSame(1, app(PluginDataPurge::class)->purge(self::APP, 'test')->rows['member_groups_applications']);
            $this->assertSame(0, GroupApplication::query()->count());
        });

        // 止めた店ではお申し込みの画面も開かない
        $this->shop('GET', self::PAGE)->assertNotFound();
    }

    public function test_the_input_rules_hold_at_the_exact_limits(): void
    {
        $this->assertInstanceOf(ApplicationInput::class, ApplicationInput::from(str_repeat('a', 100), str_repeat('b', 100), '090-1234-5678', str_repeat('c', 500)));
        $this->assertProblem('company', ApplicationInput::from(str_repeat('a', 101), null, null, null));
        $this->assertProblem('department', ApplicationInput::from('a', str_repeat('b', 101), null, null));
        $this->assertProblem('purpose', ApplicationInput::from('a', null, null, str_repeat('c', 501)));
        $this->assertProblem('company', ApplicationInput::from(['a'], null, null, null));
        $this->assertProblem('phone', ApplicationInput::from('a', null, '0312345', null));
        // 目的は改行を通し、1 行の欄は改行を断る
        $this->assertInstanceOf(ApplicationInput::class, ApplicationInput::from('a', null, null, "1 行目\r\n2 行目"));
        $this->assertProblem('department', ApplicationInput::from('a', "部署\n改行", null, null));
        $input = ApplicationInput::from(' 　株式会社 ', '', '', '');
        $this->assertInstanceOf(ApplicationInput::class, $input);
        $this->assertSame(['株式会社', null, null, null], [$input->company, $input->department, $input->phone, $input->purpose]);
    }

    // --- 補助 ---

    /**
     * @param  ApplicationInput|array<string, string>  $result
     */
    private function assertProblem(string $field, ApplicationInput|array $result): void
    {
        $this->assertIsArray($result, "{$field} を断らなかった");
        $this->assertArrayHasKey($field, $result);
    }

    private function refused(\Closure $call, string $message): void
    {
        try {
            $call();
            $this->fail("断らなかった（{$message}）");
        } catch (AdminActionRefused|ValidationException $e) {
            $text = $e instanceof AdminActionRefused ? $e->getMessage() : (string) collect($e->errors())->flatten()->first();
            $this->assertStringContainsString($message, $text);
        }
    }

    /**
     * 退会の前の本人の再確認（メールのコード）
     */
    private function confirmMember(): void
    {
        $this->shop('POST', '/account/confirm/send', ['next' => 'leave']);
        $this->shop('POST', '/account/confirm', ['code' => Mail::sent(LoginCodeMail::class)->last()->code, 'next' => 'leave'])->assertRedirect('http://mgp.localhost/account/leave');
    }

    /**
     * メールのコードで会員になってログインする。会員の台帳の ID を返す
     */
    private function login(string $email, string $shop = 'mgp'): string
    {
        $this->shop('POST', '/account/login', ['email' => $email], shop: $shop);
        $this->shop('POST', '/account/login/code', ['code' => Mail::sent(LoginCodeMail::class)->last()->code], shop: $shop)->assertRedirect("http://{$shop}.localhost/account");

        return $this->inside($shop, fn (): string => CustomerAccount::query()->whereBlind('email', $email)->sole()->id);
    }

    /**
     * ショップへ送る（会員の印を持ち回る。送るたびに 7 秒進める〔人の速さ。1 分の回数の上限にテスト自身が当たらないように〕）
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function shop(string $method, string $path, array $data = [], array $headers = [], string $shop = 'mgp'): TestResponse
    {
        $this->defaultCookies = [];
        $this->defaultHeaders = [];

        if ($this->member !== null) {
            $this->withCookie(MemberCookie::NAME, $this->member);
        }

        if ($method !== 'GET') {
            $this->travel(7)->seconds();
        }

        $this->app['auth']->forgetGuards();
        $this->app['cookie']->flushQueuedCookies();
        $url = "http://{$shop}.localhost{$path}";
        $response = $method === 'GET' ? $this->get($url, $headers) : $this->post($url, $data, $headers);

        tenancy()->end();
        $cookie = $response->getCookie(MemberCookie::NAME);

        if ($cookie !== null) {
            $this->member = (string) $cookie->getValue() === '' ? null : (string) $cookie->getValue();
        }

        return $response;
    }
}
