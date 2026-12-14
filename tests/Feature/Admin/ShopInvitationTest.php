<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Mail\OperatorInvitationMail;
use App\Admin\Models\AuditEvent;
use App\Admin\Models\Operator;
use App\Admin\Models\OperatorInvitation;
use App\Admin\Services\AccessRuleException;
use App\Admin\Services\OperatorAccess;
use App\Admin\Services\OperatorEnrollments;
use App\Admin\Services\ShopInvitations;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\OperatorSession;
use Tests\Support\SoftwareAuthenticator;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * 店の人の招待（ADR 0116）。店のオーナーが送り、受けた人はアカウントが無ければ店の人になってパスキーを登録し、
 * あれば権限が足される（下げない）。招待した側にアカウントの有無を見せない。リンクは 1 回だけ・期限つき・新しい招待で古いものは切れる。
 * 店の中のメンバーの画面は、その店の権限の行がある人だけを見せ、変えられるのもその行だけ
 */
final class ShopInvitationTest extends TestCase
{
    use DatabaseTruncation;
    use OperatorSession;
    use WithTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureAdminHost();
        $this->withoutVite();
        $this->tenant('sia');
        $this->tenant('sib');
        Mail::fake();
    }

    protected function tearDown(): void
    {
        $this->deleteTenants();

        parent::tearDown();
    }

    /**
     * 店のオーナー（店の人）を作ってパスキーで入り、直前の再確認まで済ませる
     *
     * @return array{0: Operator, 1: SoftwareAuthenticator}
     */
    private function shopOwner(string $email = 'owner@example.com', string $tenant = 'sia'): array
    {
        $owner = Operator::create(['name' => '店主', 'email' => $email]);
        $owner->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
        app(OperatorAccess::class)->grant($owner, $tenant, 'owner', 'test');
        $authenticator = $this->newAuthenticator();
        $this->enroll(app(OperatorEnrollments::class)->issue($owner, 'test')['token'], $authenticator);
        $this->reconfirm($owner, $authenticator);

        return [$owner, $authenticator];
    }

    /**
     * 送った招待のメールから、リンクの合い言葉を取り出す
     */
    private function tokenSentTo(string $email): string
    {
        $token = null;
        Mail::assertQueued(OperatorInvitationMail::class, function (OperatorInvitationMail $mail) use ($email, &$token): bool {
            if (! $mail->hasTo($email)) {
                return false;
            }

            $token = substr($mail->link, (int) strrpos($mail->link, '#') + 1);

            return true;
        });
        $this->assertIsString($token);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $token);

        return $token;
    }

    private function logout(): void
    {
        $this->send('POST', '/auth/logout')->assertNoContent();
        $this->resetRateLimit();
    }

    public function test_an_invited_newcomer_becomes_a_shop_person_of_that_shop_with_a_passkey(): void
    {
        $this->shopOwner();

        $sent = $this->send('POST', '/api/tenants/sia/members/invitations', ['email' => 'New@Example.com', 'level' => 'operate'])->assertCreated();
        $sent->assertJsonPath('invitations.0.email', 'new@example.com')->assertJsonPath('invitations.0.level', 'operate');
        $token = $this->tokenSentTo('new@example.com');
        // アドレスは暗号文で持つ（平文の @ が DB に無い）。記録にもアドレスを残さない
        $this->assertStringNotContainsString('@', (string) DB::table('operator_invitations')->value('email'));
        $sentLog = AuditEvent::query()->where('type', 'operator.invitation_sent')->firstOrFail();
        $this->assertStringNotContainsString('new@example.com', (string) json_encode($sentLog->data));

        // 受ける人（ログインしていない）
        $this->logout();
        $this->send('POST', '/auth/invitation', ['token' => $token])->assertOk()
            ->assertJsonPath('shop', '店 sia')->assertJsonPath('level', 'operate')->assertJsonPath('needs_name', true);
        // 名前が無ければ受けない（招待はまだ使える）
        $this->send('POST', '/auth/invitation/accept', ['token' => $token])->assertStatus(409);
        $accepted = $this->send('POST', '/auth/invitation/accept', ['token' => $token, 'name' => '新しい人'])->assertOk()->assertJsonPath('next', 'enroll');
        $person = Operator::query()->whereEmail('new@example.com')->firstOrFail();
        $this->assertSame([Operator::KIND_SHOP, 'staff', '新しい人'], [$person->kind, $person->role, $person->name]);

        // 今のパスキーの登録の流れでログインし、招待された店だけに入れる
        $this->enroll((string) $accepted->json('enrollment_token'), $this->newAuthenticator());
        $this->send('GET', '/api/tenants')->assertJsonCount(1, 'tenants')->assertJsonPath('tenants.0.id', 'sia')->assertJsonPath('tenants.0.level', 'operate');
        $this->send('GET', '/api/tenants/sib/overview')->assertNotFound();
        // 店のオーナーでないので、店のメンバーの画面には入れない
        $this->send('GET', '/api/tenants/sia/members')->assertForbidden();

        // リンクは 1 回だけ
        $this->logout();
        $this->send('POST', '/auth/invitation', ['token' => $token])->assertNotFound();
        $this->send('POST', '/auth/invitation/accept', ['token' => $token, 'name' => 'もう一度'])->assertNotFound();
        $this->assertSame(1, Operator::query()->where('kind', Operator::KIND_SHOP)->where('name', '新しい人')->count());
    }

    public function test_an_existing_account_gets_the_shop_added_without_lowering_and_the_inviter_cannot_tell(): void
    {
        // ほかの店ですでに使っている人（運営のスタッフ）。この店は閲覧だけ持つ
        $known = Operator::create(['name' => '担当', 'email' => 'known@example.com']);
        app(OperatorAccess::class)->grant($known, 'sib', 'money', 'test');
        app(OperatorAccess::class)->grant($known, 'sia', 'read', 'test');
        [$owner] = $this->shopOwner();

        // 招待した側の答えは、アカウントがあってもなくても同じ形
        $existing = $this->send('POST', '/api/tenants/sia/members/invitations', ['email' => 'known@example.com', 'level' => 'operate'])->assertCreated()->json();
        $fresh = $this->send('POST', '/api/tenants/sia/members/invitations', ['email' => 'nobody@example.com', 'level' => 'operate'])->assertCreated()->json();
        $this->assertSame(array_keys($existing), array_keys($fresh));
        $this->assertSame(array_keys($existing['invitations'][0]), array_keys($fresh['invitations'][1]));
        $token = $this->tokenSentTo('known@example.com');

        $this->logout();
        $this->send('POST', '/auth/invitation', ['token' => $token])->assertOk()->assertJsonPath('needs_name', false);
        // ログインしていなければ、権限を足してログインへ（新しいアカウントは作らない）
        $this->send('POST', '/auth/invitation/accept', ['token' => $token, 'name' => '無視される'])->assertOk()->assertJsonPath('next', 'login')->assertJsonMissingPath('enrollment_token');
        $access = app(OperatorAccess::class);
        $this->assertSame('operate', $access->levelFor($known, 'sia'));
        $this->assertSame('money', $access->levelFor($known, 'sib'));
        $reloaded = Operator::query()->findOrFail($known->id);
        $this->assertSame(['担当', Operator::KIND_OPERATOR], [$reloaded->name, $reloaded->kind]);

        // 低い権限の招待を受けても下げない
        $access->grant($known, 'sia', 'money', 'test');
        $low = app(ShopInvitations::class)->invite('sia', 'known@example.com', 'read', $owner);
        $lowToken = $this->tokenFromInvitation($low);
        $this->send('POST', '/auth/invitation/accept', ['token' => $lowToken])->assertOk();
        $this->assertSame('money', $access->levelFor($known, 'sia'));
    }

    /**
     * サービスから直に送った招待の合い言葉（送ったメールの中から、その招待の分を探す）
     */
    private function tokenFromInvitation(OperatorInvitation $invitation): string
    {
        $token = null;
        Mail::assertQueued(OperatorInvitationMail::class, function (OperatorInvitationMail $mail) use ($invitation, &$token): bool {
            $candidate = substr($mail->link, (int) strrpos($mail->link, '#') + 1);

            if (hash('sha256', $candidate) !== $invitation->token_hash) {
                return false;
            }

            $token = $candidate;

            return true;
        });
        $this->assertIsString($token);

        return $token;
    }

    public function test_a_signed_in_account_accepts_only_its_own_invitation(): void
    {
        $this->shopOwner();
        // 招待するのは sib の店のオーナー
        $sibOwner = Operator::create(['name' => '隣の店主', 'email' => 'sib-owner@example.com']);
        $sibOwner->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
        app(OperatorAccess::class)->grant($sibOwner, 'sib', 'owner', 'test');
        $mine = app(ShopInvitations::class)->invite('sib', 'owner@example.com', 'read', $sibOwner);
        $other = app(ShopInvitations::class)->invite('sib', 'other@example.com', 'read', $sibOwner);

        // ほかのアドレスあての招待は、ログイン中のアカウントでは受けない（アカウントを作りもしない）
        $this->send('POST', '/auth/invitation/accept', ['token' => $this->tokenFromInvitation($other), 'name' => '他人'])->assertStatus(409);
        $this->assertFalse(Operator::query()->whereEmail('other@example.com')->exists());

        $this->send('POST', '/auth/invitation/accept', ['token' => $this->tokenFromInvitation($mine)])->assertOk()->assertJsonPath('next', 'done');
        $this->send('GET', '/api/tenants')->assertJsonCount(2, 'tenants');
    }

    public function test_expired_revoked_replaced_and_disabled_invitations_cannot_be_used_and_all_answer_the_same(): void
    {
        [$owner] = $this->shopOwner();
        $service = app(ShopInvitations::class);

        $expired = $service->invite('sia', 'late@example.com', 'read', $owner);
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        $revoked = $service->invite('sia', 'gone@example.com', 'read', $owner);
        $this->send('DELETE', "/api/tenants/sia/members/invitations/{$revoked->id}")->assertOk()->assertJsonCount(0, 'invitations');
        // 同じアドレスへ送り直すと、前のリンクは切れる
        $first = $service->invite('sia', 'twice@example.com', 'read', $owner);
        $firstToken = $this->tokenFromInvitation($first);
        $service->invite('sia', 'twice@example.com', 'operate', $owner);
        // 止めたアカウントあて
        $stopped = Operator::create(['name' => '止めた人', 'email' => 'stopped@example.com']);
        $stopped->forceFill(['disabled_at' => now()])->save();
        $toStopped = $service->invite('sia', 'stopped@example.com', 'read', $owner);

        $this->logout();
        $messages = [];
        foreach ([$this->tokenFromInvitation($expired), $this->tokenFromInvitation($revoked), $firstToken, $this->tokenFromInvitation($toStopped), str_repeat('a', 64)] as $token) {
            $messages[] = $this->send('POST', '/auth/invitation/accept', ['token' => $token, 'name' => '誰か'])->assertNotFound()->json('message');
        }
        $this->assertCount(1, array_unique($messages));
        $this->assertSame([], app(OperatorAccess::class)->tenantIds($stopped));
        $this->assertFalse(Operator::query()->whereEmail('late@example.com')->exists());
    }

    public function test_an_invitation_dies_with_its_inviters_shop_ownership(): void
    {
        // 止めた・店のオーナーから外した人が出しておいた招待で、誰かを戻らせない（見直しの中 1）
        $this->shopOwner();
        $access = app(OperatorAccess::class);
        $service = app(ShopInvitations::class);
        $make = function (string $email) use ($access): Operator {
            $person = Operator::create(['name' => $email, 'email' => $email]);
            $person->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
            $access->grant($person, 'sia', 'owner', 'test');

            return $person;
        };
        $stopped = $make('stopped@example.com');
        $lowered = $make('lowered@example.com');

        $byStopped = $service->invite('sia', 'a@example.com', 'owner', $stopped);
        $byLowered = $service->invite('sia', 'b@example.com', 'owner', $lowered);
        // 画面には誰が送ったかが出る（止めた人の招待を見つけて取り消せる）
        $invited = collect((array) $this->send('GET', '/api/tenants/sia/members')->assertOk()->json('invitations'))->firstWhere('id', $byStopped->id);
        $this->assertSame('stopped@example.com', is_array($invited) ? $invited['invited_by'] : null);

        $stopped->forceFill(['disabled_at' => now()])->save();
        $access->grant($lowered, 'sia', 'money', 'test');

        $this->logout();
        $this->send('POST', '/auth/invitation/accept', ['token' => $this->tokenFromInvitation($byStopped), 'name' => 'A'])->assertNotFound();
        $this->send('POST', '/auth/invitation/accept', ['token' => $this->tokenFromInvitation($byLowered), 'name' => 'B'])->assertNotFound();
        $this->assertFalse(Operator::query()->whereEmail('a@example.com')->exists());
        $this->assertFalse(Operator::query()->whereEmail('b@example.com')->exists());
    }

    public function test_a_shop_person_without_a_passkey_gets_a_new_enrollment_and_hidden_characters_are_refused(): void
    {
        [$owner] = $this->shopOwner();
        $service = app(ShopInvitations::class);
        $first = $service->invite('sia', 'lost@example.com', 'read', $owner);
        $token = $this->tokenFromInvitation($first);
        $this->logout();

        // 並びを入れ替える文字・見えない文字の名前は断る（招待はまだ使える）
        $this->send('POST', '/auth/invitation/accept', ['token' => $token, 'name' => "店\u{202E}主"])->assertStatus(409);
        $this->send('POST', '/auth/invitation/accept', ['token' => $token, 'name' => "店\u{200B}主"])->assertStatus(409);
        // 名前は入れたが、パスキーの登録をしなかった
        $this->send('POST', '/auth/invitation/accept', ['token' => $token, 'name' => '店主'])->assertOk()->assertJsonPath('next', 'enroll');

        // 招待し直されると、もう一度パスキーの登録へ（ログインの画面へ送っても入れないので）
        $again = $service->invite('sia', 'lost@example.com', 'read', $owner);
        $this->send('POST', '/auth/invitation/accept', ['token' => $this->tokenFromInvitation($again)])->assertOk()->assertJsonPath('next', 'enroll');
        // 不正な形の合い言葉は 422（500 にしない）
        $this->send('POST', '/auth/invitation', ['token' => ['x']])->assertStatus(422);
    }

    public function test_operator_owners_hold_no_shop_rows_and_operator_staff_details_stay_hidden_from_the_shop(): void
    {
        [$owner] = $this->shopOwner();
        $access = app(OperatorAccess::class);
        // 運営のスタッフ（ほかの店でも動く人）。メールと最後のログインは店の側に見せない
        $tantou = Operator::create(['name' => '担当', 'email' => 'tantou@example.com']);
        $access->grant($tantou, 'sia', 'operate', 'test');
        $access->grant($tantou, 'sib', 'money', 'test');
        $row = collect((array) $this->send('GET', '/api/tenants/sia/members')->assertOk()->json('members'))->firstWhere('id', $tantou->id);
        $this->assertIsArray($row);
        $this->assertSame(['担当', null, null], [$row['name'], $row['email'], $row['last_login_at']]);

        // 運営のオーナーに上げると店ごとの行は消え、店の画面にも出ない。オーナーには行を足せない
        $access->setRole($tantou, 'owner', 'test');
        $this->assertSame(0, DB::table('operator_grants')->where('operator_id', $tantou->id)->count());
        $this->assertNull(collect((array) $this->send('GET', '/api/tenants/sia/members')->json('members'))->firstWhere('id', $tantou->id));
        $this->expectException(AccessRuleException::class);
        $access->grant($tantou, 'sia', 'read', 'test');
    }

    public function test_the_shop_caps_pending_invitations(): void
    {
        [$owner] = $this->shopOwner();
        $service = app(ShopInvitations::class);

        for ($i = 0; $i < ShopInvitations::MAX_PENDING; $i++) {
            $service->invite('sia', "p{$i}@example.com", 'read', $owner);
        }

        $this->send('POST', '/api/tenants/sia/members/invitations', ['email' => 'one-more@example.com', 'level' => 'read'])->assertStatus(409);
        // ほかの店の数には入らない
        $access = app(OperatorAccess::class);
        $access->grant($owner, 'sib', 'owner', 'test');
        $this->send('POST', '/api/tenants/sib/members/invitations', ['email' => 'one-more@example.com', 'level' => 'read'])->assertCreated();
    }

    public function test_the_members_screen_shows_and_changes_only_this_shop(): void
    {
        [$owner] = $this->shopOwner();
        $access = app(OperatorAccess::class);
        $staff = Operator::create(['name' => 'スタッフ', 'email' => 'staff@example.com']);
        $staff->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
        $access->grant($staff, 'sia', 'read', 'test');
        $elsewhere = Operator::create(['name' => 'よその人', 'email' => 'elsewhere@example.com']);
        $access->grant($elsewhere, 'sib', 'money', 'test');
        $operatorOwner = Operator::create(['name' => '運営', 'email' => 'unei@example.com']);
        $operatorOwner->forceFill(['role' => 'owner'])->save();

        $list = $this->send('GET', '/api/tenants/sia/members')->assertOk();
        $emails = array_column((array) $list->json('members'), 'email');
        sort($emails);
        $this->assertSame(['owner@example.com', 'staff@example.com'], $emails);
        $list->assertJsonPath('members.0.level', 'owner')->assertJsonPath('members.0.me', true);

        // この店の人の権限を変える・外す
        $this->send('PUT', "/api/tenants/sia/members/{$staff->id}", ['level' => 'money'])->assertOk();
        $this->assertSame('money', $access->levelFor($staff, 'sia'));
        // ほかの店の人・運営のオーナーには触れない（この店に権限の行が無いので 404）
        $this->send('PUT', "/api/tenants/sia/members/{$elsewhere->id}", ['level' => 'read'])->assertNotFound();
        $this->send('DELETE', "/api/tenants/sia/members/{$operatorOwner->id}")->assertNotFound();
        $this->assertSame('money', $access->levelFor($elsewhere, 'sib'));
        $this->assertNull($access->levelFor($elsewhere, 'sia'));
        // 自分が最後の店のオーナーなら、自分を下げられない
        $this->send('PUT', "/api/tenants/sia/members/{$owner->id}", ['level' => 'money'])->assertStatus(409);
        $this->send('DELETE', "/api/tenants/sia/members/{$staff->id}")->assertOk()->assertJsonCount(1, 'members');
        $this->assertNull($access->levelFor($staff, 'sia'));
        // ほかの店のメンバーの画面には入れない
        $this->send('GET', '/api/tenants/sib/members')->assertNotFound();
    }

    public function test_changes_need_a_fresh_passkey_confirmation(): void
    {
        $owner = Operator::create(['name' => '店主', 'email' => 'owner@example.com']);
        $owner->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
        app(OperatorAccess::class)->grant($owner, 'sia', 'owner', 'test');
        $this->enroll(app(OperatorEnrollments::class)->issue($owner, 'test')['token'], $this->newAuthenticator());

        $this->send('GET', '/api/tenants/sia/members')->assertOk();
        $this->send('POST', '/api/tenants/sia/members/invitations', ['email' => 'new@example.com', 'level' => 'read'])->assertStatus(423);
        Mail::assertNothingQueued();
    }
}
