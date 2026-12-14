<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Jobs\ProvisionShop;
use App\Admin\Mail\OperatorInvitationMail;
use App\Admin\Models\AuditEvent;
use App\Admin\Models\OperatorInvitation;
use App\Admin\Models\ShopRequest;
use App\Admin\Services\ShopProvisioning;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\OperatorSession;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * 店を作る依頼（SaaS の区切り 3、ADR 0117）。管理画面（運営のオーナー・直前の再確認）は依頼の行を置くだけで、
 * 店とその DB は queue の仕事（ProvisionShop）が作り、最初の店のオーナーへ招待を送る。決まり（ID・ホスト・もうある店）と上限は、置く時と作る時の両方で見る
 */
final class ShopProvisioningTest extends TestCase
{
    use DatabaseTruncation;
    use OperatorSession;
    use WithTenants;

    /** @var list<string> この試しが作らせた店（片付ける） */
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureAdminHost();
        $this->withoutVite();
        config(['tls.shops' => 'multi', 'tls.shop_domain' => 'example.test', 'tenancy.central_domains' => ['localhost', 'admin.example.test', 'api.example.test']]);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        foreach ($this->made as $id) {
            Tenant::query()->find($id)?->delete();
        }

        $this->deleteTenants();
        parent::tearDown();
    }

    private function signInAsOwner(): void
    {
        [$owner, $authenticator] = $this->enrolledOperator('owner@example.com');
        $this->reconfirm($owner, $authenticator);
    }

    public function test_the_admin_only_queues_a_request_and_the_queue_creates_the_shop_and_invites_its_owner(): void
    {
        Queue::fake();
        $this->signInAsOwner();

        $this->send('POST', '/api/shop-requests', ['id' => 'provone', 'label' => 'prov-one', 'name' => 'はじめての店', 'owner_email' => 'Tenshu@Example.com'])
            ->assertStatus(202)->assertJsonPath('requests.0.status', 'queued')->assertJsonPath('requests.0.domain', 'prov-one.example.test');
        // Web の要求の中では店を作らない（依頼を置き、仕事を積むだけ）
        $this->assertFalse(Tenant::query()->whereKey('provone')->exists());
        $request = ShopRequest::query()->firstOrFail();
        Queue::assertPushed(ProvisionShop::class, fn (ProvisionShop $job): bool => $job->requestId === $request->id);
        // アドレスは暗号文。記録にも残さない
        $this->assertStringNotContainsString('@', (string) DB::table('shop_requests')->value('owner_email'));
        $this->assertStringNotContainsString('tenshu', (string) json_encode(AuditEvent::query()->where('type', 'shop.requested')->firstOrFail()->data));

        // queue の仕事が作る
        $this->made[] = 'provone';
        (new ProvisionShop($request->id))->handle(app(ShopProvisioning::class));
        $tenant = Tenant::query()->findOrFail('provone');
        $this->assertSame(['はじめての店', ['prov-one.example.test']], [$tenant->name, $tenant->domains()->pluck('domain')->all()]);
        $this->assertSame(['created', null], [$request->refresh()->status, $request->failure]);
        // 最初の店のオーナーへ、仕組みからの招待（送った人なし）
        $invitation = OperatorInvitation::query()->where('tenant_id', 'provone')->firstOrFail();
        $this->assertSame(['owner', null], [$invitation->level, $invitation->invited_by]);
        Mail::assertQueued(OperatorInvitationMail::class, fn (OperatorInvitationMail $mail): bool => $mail->hasTo('tenshu@example.com') && $mail->inviterName === null);

        // もう一度呼ばれても、2 つ目は作らない
        (new ProvisionShop($request->id))->handle(app(ShopProvisioning::class));
        $this->assertSame(1, OperatorInvitation::query()->where('tenant_id', 'provone')->count());
        $this->assertSame('created', $request->refresh()->status);
    }

    public function test_requests_follow_the_shop_rules_and_the_caps(): void
    {
        Queue::fake();
        $this->signInAsOwner();
        $this->tenant('taken');
        $send = fn (array $over): mixed => $this->send('POST', '/api/shop-requests', $over + ['id' => 'newshop', 'label' => 'new-shop', 'name' => '店', 'owner_email' => 'a@example.com']);

        // 店の決まり（予約の名前・もうある店・国際化ドメインと紛れる名前・制御文字の名前）
        $send(['label' => 'www'])->assertStatus(409);
        $send(['id' => 'taken'])->assertStatus(409);
        // 店の ID は DB の名前になるので、ハイフンは使えない（アドレスには使える）
        $send(['id' => 'new-shop'])->assertStatus(409);
        $this->resetRateLimit();
        $send(['label' => 'ab--cd'])->assertStatus(409);
        $send(['name' => "店\u{202E}"])->assertStatus(409);
        $send(['label' => 'Bad.Label'])->assertStatus(409);

        // （依頼はログインと同じ回数の枠なので、ここで数を空にする）
        $this->resetRateLimit();
        // 同じ ID・ホストの依頼を作っている間は、二重に置かない
        $send([])->assertStatus(202);
        $send(['label' => 'other'])->assertStatus(409);
        $send(['id' => 'other'])->assertStatus(409);

        // 1 日の数と、全部の店の数（作る途中の依頼を含む）
        $this->resetRateLimit();
        config(['admin.shop_requests_per_day' => 1]);
        $send(['id' => 'third', 'label' => 'third'])->assertStatus(409)->assertJsonPath('message', '今日はこれ以上店を作れません（1 日 1 件まで）。明日もう一度お試しください');
        config(['admin.shop_requests_per_day' => 20, 'admin.max_shops' => Tenant::query()->count() + 1]);
        $send(['id' => 'third', 'label' => 'third'])->assertStatus(409);
        $this->assertSame(1, ShopRequest::query()->count());

        // 1 店舗の形では作らない
        config(['tls.shops' => 'single']);
        $send(['id' => 'fourth', 'label' => 'fourth'])->assertStatus(409);
    }

    public function test_the_queue_checks_again_and_cleans_up_what_it_started(): void
    {
        Queue::fake();
        $provisioning = app(ShopProvisioning::class);

        // 置いた後に同じ ID の店ができた: 作らずに失敗にする（前からある店に触らない）
        $late = $provisioning->request('lateshop', '後から', 'late-shop.example.test', 'a@example.com', null);
        $this->tenant('lateshop');
        $provisioning->run($late->id);
        $this->assertSame('failed', $late->refresh()->status);
        $this->assertStringContainsString('もう使われています', (string) $late->failure);
        $this->assertTrue(Tenant::query()->whereKey('lateshop')->exists());

        // 作る途中で打ち切られた: この依頼が作り始めた店を片付けて失敗にする
        $cut = $provisioning->request('cutshop', '途中', 'cut-shop.example.test', 'b@example.com', null);
        $cut->forceFill(['status' => 'creating', 'started_at' => now()->subSecond()])->save();
        $this->made[] = 'cutshop';
        Tenant::create(['id' => 'cutshop', 'name' => '途中']);
        (new ProvisionShop($cut->id))->failed(new RuntimeException('timeout'));
        $this->assertSame('failed', $cut->refresh()->status);
        $this->assertFalse(Tenant::query()->whereKey('cutshop')->exists());
        Mail::assertNothingQueued();
    }

    public function test_only_operator_owners_after_reconfirming_can_request(): void
    {
        [$owner] = $this->enrolledOperator('owner@example.com');
        $this->send('GET', '/api/shop-requests')->assertOk()->assertJsonPath('shop_domain', 'example.test');
        $this->send('POST', '/api/shop-requests', ['id' => 'x1', 'label' => 'x1', 'name' => '店', 'owner_email' => 'a@example.com'])->assertStatus(423);
        $this->assertSame(0, ShopRequest::query()->count());
        $this->assertSame('owner', $owner->role);
    }
}
