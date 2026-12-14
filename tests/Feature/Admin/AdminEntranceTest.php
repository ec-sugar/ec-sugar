<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Mail\OperatorInvitationMail;
use App\Admin\Mail\OperatorSecurityMail;
use App\Admin\Models\AuditEvent;
use App\Admin\Models\Operator;
use App\Admin\Models\OperatorRecoveryCode;
use App\Admin\Models\OperatorRecoveryRequest;
use App\Admin\Services\AdminEntrance;
use App\Admin\Services\OperatorAccess;
use App\Admin\Services\OperatorEmailRecovery;
use App\Admin\Services\OperatorEnrollments;
use App\Admin\Services\ShopInvitations;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OperatorSession;
use Tests\Support\SoftwareAuthenticator;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * 管理画面の入口を開いた形（ADMIN_ENTRANCE=open。ADR 0119）。
 *
 * ホストは誰でも開けるが、運営のアカウントは決めた接続元からしか使えない（ログインの完了・ログインした後の毎回・
 * パスキーの登録・回復・運営あての招待）。店の人はどこからでも。既定（restricted）の動きは変えない
 */
final class AdminEntranceTest extends TestCase
{
    use DatabaseTruncation;
    use OperatorSession;
    use WithTenants;

    private const string OFFICE = '203.0.113.5';

    private const string OUTSIDE = '198.51.100.77';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureAdminHost();
        $this->withoutVite();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        $this->deleteTenants();
        parent::tearDown();
    }

    private function at(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function open(): void
    {
        config(['admin.entrance' => 'open', 'admin.allowed_ips' => [self::OFFICE.'/32']]);
    }

    /**
     * 店の人を作り、パスキーを登録してログインした状態にする
     *
     * @return array{0: Operator, 1: SoftwareAuthenticator}
     */
    private function shopPerson(string $email, string $tenant): array
    {
        $person = Operator::create(['name' => '店の人', 'email' => $email]);
        $person->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
        app(OperatorAccess::class)->grant($person, $tenant, 'owner', 'test');
        $authenticator = $this->newAuthenticator();
        $this->enroll(app(OperatorEnrollments::class)->issue($person, 'test')['token'], $authenticator);

        return [$person, $authenticator];
    }

    /**
     * @return TestResponse<Response>
     */
    private function login(Operator $operator, SoftwareAuthenticator $authenticator): TestResponse
    {
        $this->resetRateLimit();
        $this->sessionId = null;
        $assertion = $authenticator->assert($this->ceremonyOptions('/auth/login/options'), $operator->getPasskeyUserHandle());

        return $this->send('POST', '/auth/login', ['credential' => $assertion]);
    }

    /**
     * 運営のオーナーあての「許可していない接続元から使われようとした」の知らせの数
     *
     * @phpstan-impure
     */
    private function outsideNotices(string $what): int
    {
        return Mail::queued(OperatorSecurityMail::class, fn (OperatorSecurityMail $m): bool => $m->kind === OperatorSecurityMail::OUTSIDE_ATTEMPT
            && $m->hasTo('owner@example.com') && $m->subjectName === $what && str_contains($m->render(), '断りました'))->count();
    }

    public function test_the_default_keeps_the_whole_host_behind_the_allowed_sources(): void
    {
        $this->assertSame('restricted', (require base_path('config/admin.php'))['entrance']);
        $this->assertFalse(AdminEntrance::open());
        config(['admin.allowed_ips' => [self::OFFICE.'/32']]);

        foreach (['/auth/csrf', '/auth/login/options', '/login', '/signup'] as $path) {
            $this->at(self::OUTSIDE)->send('GET', $path)->assertNotFound();
        }

        $this->at(self::OFFICE)->send('GET', '/auth/csrf')->assertNoContent();

        // 決まった値のほかは、閉じる側に倒す
        foreach (['OPEN', 'true', '1', ''] as $value) {
            config(['admin.entrance' => $value]);
            $this->at(self::OUTSIDE)->send('GET', '/auth/csrf')->assertNotFound();
        }
    }

    public function test_when_open_anyone_reaches_the_host_but_operator_accounts_work_only_from_the_allowed_sources(): void
    {
        $this->tenant('mise');
        config(['admin.allowed_ips' => [self::OFFICE.'/32']]);
        $this->at(self::OFFICE);
        [$owner, $ownerKey] = $this->enrolledOperator('owner@example.com');
        $this->send('POST', '/auth/logout')->assertNoContent();
        $this->sessionId = null;
        [$person, $personKey] = $this->shopPerson('tenshu@example.com', 'mise');
        $this->send('POST', '/auth/logout')->assertNoContent();

        $this->open();
        // ホストは外からも開ける（ログインの画面・挑戦の発行）
        $this->at(self::OUTSIDE)->send('GET', '/auth/csrf')->assertNoContent();
        $this->send('GET', '/login')->assertOk();

        // 店の人は外からログインして、自分の店を使える
        $this->login($person, $personKey)->assertOk();
        $this->send('GET', '/auth/me')->assertOk()->assertJsonPath('operator.email', 'tenshu@example.com');
        $this->send('GET', '/api/tenants/mise/overview')->assertOk();
        // 外から入れても、店の人は店の人のまま（運営のオーナーだけの経路には届かない）
        $this->send('GET', '/api/members')->assertForbidden();
        $this->send('POST', '/auth/logout')->assertNoContent();

        // 運営のアカウントは、正しいパスキーでも外からは入れない（答えは止めたアカウントの時と同じ）
        $this->login($owner, $ownerKey)->assertStatus(422)->assertJsonPath('errors.credential.0', 'このアカウントではログインできません。');
        $this->send('GET', '/auth/me')->assertUnauthorized();
        $this->assertSame('source', AuditEvent::query()->where('type', 'operator.login_failed')->latest('id')->firstOrFail()->data['reason']);
        // 合ったパスキーが外から使われたことを、本人へ知らせる（1 時間に 1 通まで）
        $this->assertSame(1, $this->outsideNotices('パスキー'));
        $again = fn (): TestResponse => $this->send('POST', '/auth/login', ['credential' => $ownerKey->assert($this->ceremonyOptions('/auth/login/options'), $owner->getPasskeyUserHandle())]);
        $again()->assertStatus(422);
        $this->assertSame(1, $this->outsideNotices('パスキー'));
        $this->travel(61)->minutes();
        $again()->assertStatus(422);
        $this->assertSame(2, $this->outsideNotices('パスキー'));
        $this->travelBack();

        // 決めた接続元からは入れる。そのセッションを外へ持ち出すと、次のリクエストで締め出されて行も終わる
        $this->at(self::OFFICE)->login($owner, $ownerKey)->assertOk();
        $this->send('GET', '/api/tenants')->assertOk();
        $this->at(self::OUTSIDE)->send('GET', '/api/tenants')->assertUnauthorized();
        $this->assertSame('source', AuditEvent::query()->where('type', 'operator.session_ended')->latest('id')->firstOrFail()->data['reason']);
        $this->at(self::OFFICE)->send('GET', '/api/tenants')->assertUnauthorized();

        // 一覧が空の本番では、開いた形でも運営は誰も入れない（店の人は入れる）。閉じた形では、店の人も一覧の中からだけ
        config(['admin.allowed_ips' => []]);
        $this->app->instance('env', 'production');
        $this->assertFalse(AdminEntrance::allows($owner, self::OFFICE));
        $this->assertTrue(AdminEntrance::allows($person, self::OUTSIDE));
        config(['admin.entrance' => 'restricted']);
        $this->assertFalse(AdminEntrance::allows($person, self::OUTSIDE));
        $this->app->instance('env', 'testing');
    }

    public function test_when_open_operator_passkeys_recovery_and_invitations_stay_inside_the_allowed_sources(): void
    {
        $this->tenant('mise');
        config(['admin.allowed_ips' => [self::OFFICE.'/32']]);
        $this->at(self::OFFICE);
        [$owner, $ownerKey] = $this->enrolledOperator('owner@example.com');
        $this->reconfirm($owner, $ownerKey);
        $codes = $this->send('POST', '/auth/recovery-codes')->assertOk()->json('codes');
        $this->send('POST', '/auth/logout')->assertNoContent();
        $this->open();

        // 回復用のコード: 外からは、合っていても違う時と同じ答えで、コードは使われない
        $this->resetRateLimit();
        $this->sessionId = null;
        $this->at(self::OUTSIDE)->send('POST', '/auth/recovery', ['email' => 'owner@example.com', 'code' => $codes[0]])->assertStatus(422);
        $this->assertSame(0, OperatorRecoveryCode::query()->whereNotNull('used_at')->count());
        // 合ったコードが外から使われたことは、その運営の記録に残る（打ち間違いと見分けられる）
        Mail::assertQueued(OperatorSecurityMail::class, fn (OperatorSecurityMail $m): bool => $m->kind === OperatorSecurityMail::OUTSIDE_ATTEMPT && $m->subjectName === '回復用のコード');
        $this->assertEquals(['reason' => 'source', 'via' => 'code'], AuditEvent::query()->where('type', 'operator.recovery_failed')->where('operator_id', $owner->id)->firstOrFail()->data);

        // メールでの回復: 外からの申し込みには送らない（答えは同じ）
        $this->send('POST', '/auth/recovery/email', ['email' => 'owner@example.com'])->assertStatus(202);
        Mail::assertNotQueued(OperatorSecurityMail::class, fn (OperatorSecurityMail $m): bool => $m->kind === OperatorSecurityMail::RECOVERY_LINK);

        // パスキーの登録のリンク: 運営のアカウントの分は、外からは使えない
        $token = app(OperatorEnrollments::class)->issue($owner, 'test')['token'];
        $this->resetRateLimit();
        $this->send('POST', '/auth/enrollment', ['token' => $token])->assertStatus(422);
        $this->assertSame(['reason' => 'source'], AuditEvent::query()->where('type', 'operator.enrollment_rejected')->where('operator_id', $owner->id)->firstOrFail()->data);
        // 種類が違えば、同じ 1 時間でも別に知らせる（コードの知らせの後でも、リンクの知らせが出る）。同じ種類は重ねない
        $this->assertSame(1, $this->outsideNotices('パスキーの登録のリンク'));
        $this->send('POST', '/auth/enrollment', ['token' => $token])->assertStatus(422);
        $this->assertSame(1, $this->outsideNotices('パスキーの登録のリンク'));
        $this->assertSame(1, $this->outsideNotices('回復用のコード'));

        // 運営あての招待: 外からは受けられない
        $staff = Operator::create(['name' => 'Staff', 'email' => 'staff@example.com']);
        $invitation = fn (): string => substr((string) Mail::queued(OperatorInvitationMail::class)->last()?->link, -64);
        app(ShopInvitations::class)->invite('mise', 'staff@example.com', 'read', $owner);
        $this->resetRateLimit();
        $this->send('POST', '/auth/invitation/accept', ['token' => $invitation()])->assertNotFound();
        $this->assertNull(app(OperatorAccess::class)->levelFor($staff->refresh(), 'mise'));

        // 決めた接続元からは、どれも今までどおり
        $this->resetRateLimit();
        $this->at(self::OFFICE)->send('POST', '/auth/enrollment', ['token' => $token])->assertOk();
        $this->resetRateLimit();
        $this->sessionId = null;
        $this->send('POST', '/auth/recovery', ['email' => 'owner@example.com', 'code' => $codes[0]])->assertOk();
        $this->send('POST', '/auth/recovery/email', ['email' => 'owner@example.com'])->assertStatus(202);
        Mail::assertQueued(OperatorSecurityMail::class, fn (OperatorSecurityMail $m): bool => $m->kind === OperatorSecurityMail::RECOVERY_LINK);

        // 店の人の分は、外からでも登録・回復の申し込みができる
        $person = Operator::create(['name' => '店の人', 'email' => 'tenshu@example.com']);
        $person->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
        $this->resetRateLimit();
        $this->sessionId = null;
        $this->at(self::OUTSIDE)->enroll(app(OperatorEnrollments::class)->issue($person, 'test')['token'], $this->newAuthenticator());
        $this->send('GET', '/auth/me')->assertOk()->assertJsonPath('operator.email', 'tenshu@example.com');
    }

    public function test_when_open_email_recovery_of_an_operator_cannot_be_blocked_or_advanced_from_outside(): void
    {
        config(['admin.allowed_ips' => [self::OFFICE.'/32']]);
        $this->at(self::OFFICE);
        [$owner] = $this->enrolledOperator('owner@example.com');
        $this->send('POST', '/auth/logout')->assertNoContent();
        $this->sessionId = null;
        $this->open();
        $links = fn (): int => Mail::queued(OperatorSecurityMail::class, fn (OperatorSecurityMail $m): bool => $m->kind === OperatorSecurityMail::RECOVERY_LINK)->count();

        // 外のいくつもの接続元から申し込みを重ねても、送られず、中にいる本人の 1 日の枠は減らない
        foreach (range(1, 14) as $n) {
            $this->at("198.51.100.{$n}")->send('POST', '/auth/recovery/email', ['email' => 'owner@example.com'])->assertStatus(202);
        }

        $this->assertSame(0, $links());
        // （外の側の枠は 1 日 10 回で止まる。中の側の枠とは別）
        $this->assertSame(OperatorEmailRecovery::EMAIL_DAILY_LIMIT, AuditEvent::query()->where('type', 'operator.recovery_failed')->where('operator_id', $owner->id)->where('data->via', 'email')->count());
        $this->at(self::OFFICE)->send('POST', '/auth/recovery/email', ['email' => 'owner@example.com'])->assertStatus(202);
        $this->assertSame(1, $links());
        $mail = Mail::queued(OperatorSecurityMail::class, fn (OperatorSecurityMail $m): bool => $m->kind === OperatorSecurityMail::RECOVERY_LINK)->last();
        $token = substr((string) $mail?->link, -64);

        // メールのリンクを外で開いても、待ちに入らない（無いリンクと同じ答え）。中で開けば入る
        $this->resetRateLimit();
        $this->at(self::OUTSIDE)->send('POST', '/auth/recovery/email/confirm', ['token' => $token])->assertStatus(422);
        $this->assertSame(0, OperatorRecoveryRequest::query()->whereNotNull('browser_hash')->count());
        $browser = $this->at(self::OFFICE)->send('POST', '/auth/recovery/email/confirm', ['token' => $token])->assertOk()->getCookie(OperatorEmailRecovery::COOKIE)?->getValue();
        $this->assertIsString($browser);

        // 待ちの後に外から受け取ろうとしても、申し込みは使われず、パスキーの消せない 24 時間にも入らない。中からは受け取れる
        $this->travel(24)->hours();
        $this->travel(1)->minutes();
        $this->resetRateLimit();
        $this->withCredentials()->withCookie(OperatorEmailRecovery::COOKIE, $browser);
        $this->at(self::OUTSIDE)->send('POST', '/auth/recovery/email/finish')->assertStatus(422);
        $this->assertSame(0, OperatorRecoveryRequest::query()->whereNotNull('used_at')->count());
        $this->assertFalse($owner->refresh()->recentlyRecovered());
        $this->withCredentials()->withCookie(OperatorEmailRecovery::COOKIE, $browser);
        $this->at(self::OFFICE)->send('POST', '/auth/recovery/email/finish')->assertOk()->assertJsonStructure(['url']);
        $this->assertTrue($owner->refresh()->recentlyRecovered());
    }

    public function test_when_closed_shop_people_too_stay_inside_the_allowed_sources(): void
    {
        $this->tenant('mise');
        config(['admin.allowed_ips' => [self::OFFICE.'/32']]);
        $this->at(self::OFFICE);
        [$person] = $this->shopPerson('tenshu@example.com', 'mise');
        $this->send('GET', '/api/tenants/mise/overview')->assertOk();

        // 閉じた形（既定）では、店の人のセッションも外からは 404（管理画面があることも教えない）
        $this->at(self::OUTSIDE)->send('GET', '/api/tenants/mise/overview')->assertNotFound();
        $this->send('GET', '/auth/login/options')->assertNotFound();
        $this->assertFalse(AdminEntrance::allows($person, self::OUTSIDE));
        $this->at(self::OFFICE)->send('GET', '/api/tenants/mise/overview')->assertOk();
    }
}
