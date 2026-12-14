<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Mail\OperatorShopEntryMail;
use App\Admin\Models\AuditEvent;
use App\Admin\Models\Operator;
use App\Admin\Services\OperatorAccess;
use App\Admin\Services\OperatorEnrollments;
use App\Admin\Services\OperatorShopEntries;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\OperatorSession;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * 運営の立ち入り（ADR 0116 の 4）。店の人のいる店に運営が入ったら、運営 × 店 × 日に 1 回だけ記録し、
 * その店の有効な店のオーナー（店の人）にメールで知らせる。運営だけの店・店の人自身の出入りでは何もしない。記録は店のオーナーだけが店のホームで見る
 */
final class OperatorShopEntryTest extends TestCase
{
    use DatabaseTruncation;
    use OperatorSession;
    use WithTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureAdminHost();
        $this->withoutVite();
        $this->tenant('sea', 'みどり商店');
        $this->tenant('seb');
        Mail::fake();
    }

    protected function tearDown(): void
    {
        $this->deleteTenants();

        parent::tearDown();
    }

    private function shopPerson(string $email, string $tenant, string $grant): Operator
    {
        $person = Operator::create(['name' => "店の {$email}", 'email' => $email]);
        $person->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
        app(OperatorAccess::class)->grant($person, $tenant, $grant, 'test');

        return $person;
    }

    public function test_an_operator_entering_a_shop_with_shop_people_is_noted_once_a_day_and_the_shop_owners_are_told(): void
    {
        $this->shopPerson('owner@example.com', 'sea', 'owner');
        $this->shopPerson('staff@example.com', 'sea', 'read');
        $stopped = $this->shopPerson('stopped@example.com', 'sea', 'owner');
        $stopped->forceFill(['disabled_at' => now()])->save();
        [$operator] = $this->enrolledOperator('unei@example.com');

        $this->send('GET', '/api/tenants/sea/overview')->assertOk();
        $this->send('GET', '/api/tenants/sea/listings')->assertOk();
        // 運営だけの店（店の人がいない）では記録も知らせもしない
        $this->send('GET', '/api/tenants/seb/overview')->assertOk();

        $this->assertSame(1, DB::table('operator_shop_entries')->count());
        $this->assertSame(['sea', $operator->id], [DB::table('operator_shop_entries')->value('tenant_id'), DB::table('operator_shop_entries')->value('operator_id')]);
        // 知らせは有効な店のオーナーにだけ、1 通（同じ日の 2 回目は送らない）
        Mail::assertQueued(OperatorShopEntryMail::class, 1);
        Mail::assertQueued(OperatorShopEntryMail::class, fn (OperatorShopEntryMail $mail): bool => $mail->hasTo('owner@example.com')
            && $mail->shopName === 'みどり商店' && $mail->operatorName === 'Hana');
        $this->assertSame(1, AuditEvent::query()->where('type', 'operator.shop_entered')->where('tenant_id', 'sea')->count());

        // 次の日はまた 1 回（ログインのセッションは日をまたいで切れるので、入る所〔EnterTenant が呼ぶ〕を直に呼ぶ）
        $this->travel(1)->days();
        app(OperatorShopEntries::class)->note($operator, 'sea', 'みどり商店');
        app(OperatorShopEntries::class)->note($operator, 'sea', 'みどり商店');
        Mail::assertQueued(OperatorShopEntryMail::class, 2);
        $this->assertSame(2, DB::table('operator_shop_entries')->count());
    }

    public function test_shop_people_moving_in_their_own_shop_are_not_noted_and_only_shop_owners_see_the_record(): void
    {
        $owner = $this->shopPerson('owner@example.com', 'sea', 'owner');
        $this->shopPerson('kaikei@example.com', 'sea', 'money');
        DB::table('operator_shop_entries')->insert([
            'id' => '01kaaaaaaaaaaaaaaaaaaaaaaa', 'operator_id' => $owner->id, 'tenant_id' => 'seb', 'entered_on' => now()->toDateString(), 'first_at' => now(),
        ]);
        [$operator] = $this->enrolledOperator('unei@example.com');
        $this->send('GET', '/api/tenants/sea/overview')->assertOk();
        $this->send('POST', '/auth/logout')->assertNoContent();
        $queued = count(Mail::queued(OperatorShopEntryMail::class));

        // 店の人が自分の店を開いても記録しない
        $this->enroll(app(OperatorEnrollments::class)->issue($owner, 'test')['token'], $this->newAuthenticator());
        $entries = $this->send('GET', '/api/tenants/sea/operator-entries')->assertOk();
        $this->assertCount($queued, Mail::queued(OperatorShopEntryMail::class));
        $this->assertSame(2, DB::table('operator_shop_entries')->count());
        // 見えるのはこの店の分だけ（ほかの店の行は出ない）
        $entries->assertJsonCount(1, 'entries')->assertJsonPath('entries.0.name', $operator->name)->assertJsonPath('entries.0.date', now('Asia/Tokyo')->toDateString());

        // 店のオーナーでない店の人は見られない
        $this->send('POST', '/auth/logout')->assertNoContent();
        $this->resetRateLimit();
        $money = Operator::query()->whereEmail('kaikei@example.com')->firstOrFail();
        $this->enroll(app(OperatorEnrollments::class)->issue($money, 'test')['token'], $this->newAuthenticator());
        $this->send('GET', '/api/tenants/sea/operator-entries')->assertForbidden();
    }
}
