<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Jobs\ProvisionShop;
use App\Admin\Mail\OperatorInvitationMail;
use App\Admin\Mail\ShopSignupMail;
use App\Admin\Models\AuditEvent;
use App\Admin\Models\ShopRequest;
use App\Admin\Models\ShopSignup;
use App\Admin\Services\ShopProvisioning;
use App\Admin\Services\ShopSignups;
use App\Models\Tenant;
use App\Storefront\Access\ClientSource;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Mockery;
use RuntimeException;
use Tests\Support\OperatorSession;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * 店の申し込み（SaaS の区切り 4、ADR 0118）。誰でも: メールアドレス → メールのコード → 店の名前とアドレス → 店を作る依頼（ADR 0117）。
 * コードを確かめる前は何も作らない・始めたブラウザだけが進める・1 つのメールで 1 店・回数と数の上限・既定は無効
 */
final class ShopSignupTest extends TestCase
{
    use DatabaseTruncation;
    use OperatorSession;
    use WithTenants;

    /** @var list<string> この試しが作らせた店（片付ける） */
    private array $made = [];

    /** 見せかけの Cloudflare の答え方（deny・allow・down） */
    private string $cloudflare = 'deny';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureAdminHost();
        $this->withoutVite();
        config(['admin.signup.enabled' => true, 'tls.shops' => 'multi', 'tls.shop_domain' => 'example.test', 'tenancy.central_domains' => ['localhost', 'admin.example.test', 'api.example.test']]);
        Mail::fake();
        Queue::fake();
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

    /**
     * 始めて、届いたコードと一緒に返す
     *
     * @return array{signup: string, token: string, code: string}
     */
    private function begin(string $email): array
    {
        $started = $this->send('POST', '/auth/signup/start', ['email' => $email])->assertStatus(202)->json();
        $mail = Mail::queued(ShopSignupMail::class, fn (ShopSignupMail $m): bool => $m->kind === ShopSignupMail::CODE && $m->hasTo(mb_strtolower($email)))->last();
        $this->assertInstanceOf(ShopSignupMail::class, $mail);

        return $started + ['code' => (string) $mail->code];
    }

    /**
     * @param  array{signup: string, token: string, code: string}  $s
     * @return array{signup: string, token: string}
     */
    private function who(array $s): array
    {
        return ['signup' => $s['signup'], 'token' => $s['token']];
    }

    public function test_an_address_is_confirmed_by_code_before_anything_is_made_and_then_the_queue_makes_the_shop(): void
    {
        config(['admin.signup.terms_url' => 'https://example.test/terms']);
        $this->send('GET', '/auth/signup')->assertOk()->assertExactJson(['enabled' => true, 'shop_domain' => 'example.test', 'turnstile_site_key' => null, 'terms_url' => 'https://example.test/terms']);

        $s = $this->begin('Tenshu@Example.com');
        // コードを確かめる前は、申し込みの行のほかは何も作らない。アドレスは暗号文、コードと印はハッシュだけ
        $this->assertSame([0, 1], [ShopRequest::query()->count(), ShopSignup::query()->count()]);
        $row = (array) DB::table('shop_signups')->first();
        $this->assertStringNotContainsString('@', (string) $row['email']);
        $this->assertStringNotContainsString($s['code'], json_encode($row, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($s['token'], json_encode($row, JSON_THROW_ON_ERROR));
        $this->send('POST', '/auth/signup/status', $this->who($s))->assertOk()->assertExactJson(['step' => 'code']);

        // 確かめていない申し込みでは、店を頼めない
        $shop = ['name' => 'はじめての店', 'label' => 'Hajime-Te', 'terms' => true];
        $this->send('POST', '/auth/signup/shop', $this->who($s) + $shop)->assertStatus(409);
        // 違うコードは断る。合うコードで次の段へ（もう一度確かめても同じ）
        $wrong = $s['code'] === '000000' ? '000001' : '000000';
        $this->send('POST', '/auth/signup/verify', $this->who($s) + ['code' => $wrong])->assertStatus(409);
        $this->send('POST', '/auth/signup/verify', $this->who($s) + ['code' => substr($s['code'], 0, 3).' '.substr($s['code'], 3)])->assertOk()->assertExactJson(['step' => 'shop']);
        $this->send('POST', '/auth/signup/verify', $this->who($s) + ['code' => $s['code']])->assertOk();
        $this->assertSame(1, AuditEvent::query()->where('type', 'signup.verified')->count());

        // 規約を示している時は、同意が無いと頼めない
        $this->send('POST', '/auth/signup/shop', $this->who($s) + ['terms' => false] + $shop)->assertStatus(409);
        $this->assertSame(0, ShopRequest::query()->count());

        // 頼むと、店を作る依頼を 1 つ置くだけ（Web の要求の中では作らない）。店の ID はアドレスの 1 段目からハイフンを除いたもの（DB の名前になる）
        $this->send('POST', '/auth/signup/shop', $this->who($s) + $shop)->assertStatus(202)->assertExactJson(['step' => 'queued', 'domain' => 'hajime-te.example.test']);
        $request = ShopRequest::query()->firstOrFail();
        $this->assertSame(['hajimete', 'hajime-te.example.test', 'signup', 'tenshu@example.com', null], [$request->tenant_id, $request->domain, $request->source, $request->owner_email, $request->requested_by]);
        $this->assertFalse(Tenant::query()->whereKey('hajimete')->exists());
        Queue::assertPushed(ProvisionShop::class, fn (ProvisionShop $job): bool => $job->requestId === $request->id);
        $signup = ShopSignup::query()->firstOrFail();
        $this->assertSame([$request->id, 'https://example.test/terms'], [$signup->shop_request_id, $signup->terms_url]);
        $this->assertNotNull($signup->terms_accepted_at);
        // 同じ申し込みで 2 つ目は頼めない
        $this->send('POST', '/auth/signup/shop', $this->who($s) + ['label' => 'futatsume'] + $shop)->assertStatus(409);
        $this->assertSame(1, ShopRequest::query()->count());

        // queue の仕事が作り、最初の店のオーナーへ招待が届く。申し込んだブラウザは様子を聞ける
        $this->made[] = 'hajimete';
        (new ProvisionShop($request->id))->handle(app(ShopProvisioning::class));
        $this->assertSame('はじめての店', Tenant::query()->findOrFail('hajimete')->name);
        Mail::assertQueued(OperatorInvitationMail::class, fn (OperatorInvitationMail $m): bool => $m->hasTo('tenshu@example.com') && $m->inviterName === null);
        $this->send('POST', '/auth/signup/status', $this->who($s))->assertOk()->assertExactJson(['step' => 'created', 'domain' => 'hajime-te.example.test', 'failure' => null]);
        // 記録にアドレスを残さない
        $this->assertStringNotContainsString('tenshu', (string) json_encode(AuditEvent::query()->whereIn('type', ['signup.started', 'signup.verified', 'shop.requested'])->pluck('data')));

        // 1 つのメールで 1 店: 同じアドレスでもう一度始めても答えは同じ形で、届くのはコードではなく「もうあります」の知らせ。その申し込みは進めない
        $this->resetRateLimit();
        $again = $this->send('POST', '/auth/signup/start', ['email' => 'tenshu@example.com'])->assertStatus(202)->json();
        $this->assertSame(['signup', 'token'], array_keys($again));
        $this->assertSame(1, Mail::queued(ShopSignupMail::class, fn (ShopSignupMail $m): bool => $m->kind === ShopSignupMail::CODE)->count());
        Mail::assertQueued(ShopSignupMail::class, fn (ShopSignupMail $m): bool => $m->kind === ShopSignupMail::ALREADY && $m->code === null && $m->hasTo('tenshu@example.com'));
        // 始めたブラウザから見える様子は、店が無いアドレスの時と同じ（もう店があるかを、メールを読まずに見分けさせない）。どのコードでも進めない
        $this->send('POST', '/auth/signup/status', $again)->assertOk()->assertExactJson(['step' => 'code']);
        $this->send('POST', '/auth/signup/verify', $again + ['code' => '000000'])->assertStatus(409);
        $this->assertTrue(ShopSignup::query()->findOrFail($again['signup'])->expires_at->isFuture());
        // + より後ろを変えただけのアドレスも、同じ人として数える
        $this->resetRateLimit();
        $this->send('POST', '/auth/signup/start', ['email' => 'tenshu+2@example.com'])->assertStatus(202);
        $this->assertSame(1, Mail::queued(ShopSignupMail::class, fn (ShopSignupMail $m): bool => $m->kind === ShopSignupMail::CODE)->count());
        Mail::assertQueued(ShopSignupMail::class, fn (ShopSignupMail $m): bool => $m->kind === ShopSignupMail::ALREADY && $m->hasTo('tenshu+2@example.com'));
    }

    public function test_only_the_browser_that_started_can_go_on_and_wrong_codes_run_out(): void
    {
        $s = $this->begin('a@example.com');
        $other = ['signup' => $s['signup'], 'token' => str_repeat('0', 64)];

        // 印が違えば、合うコードでも進めない。回数も数えない（他人が本人を締め出せない）
        $this->send('POST', '/auth/signup/verify', $other + ['code' => $s['code']])->assertStatus(409);
        // 印が違う時に返るのは、行の無い ID と同じ「コードを待っている」だけ（本当の様子は、印が合う時にしか見えない）
        $this->send('POST', '/auth/signup/status', $other)->assertOk()->assertExactJson(['step' => 'code']);
        $this->send('POST', '/auth/signup/status', ['signup' => str_repeat('z', 26), 'token' => $s['token']])->assertStatus(404);
        $this->assertSame(0, ShopSignup::query()->firstOrFail()->attempts);

        // 5 回外すと、合うコードでも進めない
        $wrong = $s['code'] === '000000' ? '000001' : '000000';

        foreach (range(1, 5) as $ignored) {
            $this->send('POST', '/auth/signup/verify', $this->who($s) + ['code' => $wrong])->assertStatus(409);
        }

        $this->send('POST', '/auth/signup/verify', $this->who($s) + ['code' => $s['code']])->assertStatus(409);
        $this->assertNull(ShopSignup::query()->firstOrFail()->verified_at);

        // コードは 15 分、確かめた後は 30 分
        $this->resetRateLimit();
        $t = $this->begin('b@example.com');
        $this->travel(16)->minutes();
        $this->send('POST', '/auth/signup/verify', $this->who($t) + ['code' => $t['code']])->assertStatus(409);
        $this->resetRateLimit();
        $u = $this->begin('c@example.com');
        $this->send('POST', '/auth/signup/verify', $this->who($u) + ['code' => $u['code']])->assertOk();
        $this->travel(31)->minutes();
        $this->send('POST', '/auth/signup/shop', $this->who($u) + ['name' => '店', 'label' => 'late-shop'])->assertStatus(409);
        $this->assertSame(0, ShopRequest::query()->count());
    }

    public function test_addresses_follow_the_shop_rules_and_one_address_gets_one_shop(): void
    {
        $this->tenant('taken');
        $s = $this->begin('a@example.com');
        $this->send('POST', '/auth/signup/verify', $this->who($s) + ['code' => $s['code']])->assertOk();
        $ask = fn (array $who, array $over): mixed => $this->send('POST', '/auth/signup/shop', $this->who($who) + $over + ['name' => '店', 'label' => 'my-shop']);

        // 短い・形が違う・予約の名前（ハイフンを挟んでも）・運営や支払いを装える名前・運営の店の名前の形・国際化ドメインと紛れる名前・
        // もうある店（ハイフンを挟んだ似たアドレスも）・制御文字の名前
        foreach (['ab', 'bad.label', '-abc', 'www', 'admin', 'ad-min', 'official', 'stripe', 'login', 'demo-sake', 'ec-sugar-shop', 'ab--cd', 'taken', 'ta-ken',
            // ハイフンの入れ方・前後に語を足すことで、決まりを越えさせない
            'o-fficial', 'd-ev', 'lo-gin', 'my-ec-sugar', 'the-ecsugar', 'stripe-pay', 'official-shop', 'demoshop'] as $label) {
            $ask($s, ['label' => $label])->assertStatus(409);
            // （接続元ごとの 1 分の回数の枠を空にする）
            $this->resetRateLimit();
        }

        $ask($s, ['name' => "店\u{202E}"])->assertStatus(409);
        $this->assertSame(0, ShopRequest::query()->count());

        // 同じアドレスの申し込みを 2 つ確かめても、店を頼めるのは 1 つ（待っている・作っている依頼も数える）
        $this->resetRateLimit();
        $t = $this->begin('A@example.com');
        $this->send('POST', '/auth/signup/verify', $this->who($t) + ['code' => $t['code']])->assertOk();
        $ask($s, [])->assertStatus(202);
        $ask($t, ['label' => 'second-shop'])->assertStatus(409)->assertJsonPath('message', 'このメールアドレスでは、もう店を作っています（1 つのメールアドレスで 1 店まで）');
        // + より後ろ・Gmail のドットを変えただけのアドレスは、同じ人として数える（確かめる前に始めていた申し込みも、店は頼めない）
        $this->assertSame(ShopProvisioning::countIndex('a.b+x@googlemail.com'), ShopProvisioning::countIndex('AB@gmail.com'));
        $this->assertNotSame(ShopProvisioning::countIndex('a.b@example.com'), ShopProvisioning::countIndex('ab@example.com'));
        ShopRequest::query()->update(['status' => 'failed']);
        $this->resetRateLimit();
        $plus = $this->begin('a+two@example.com');
        $this->send('POST', '/auth/signup/verify', $this->who($plus) + ['code' => $plus['code']])->assertOk();
        ShopRequest::query()->update(['status' => 'queued', 'failure' => null]);
        $ask($plus, ['label' => 'plus-shop'])->assertStatus(409)->assertJsonPath('message', 'このメールアドレスでは、もう店を作っています（1 つのメールアドレスで 1 店まで）');
        // ほかの人が同じアドレスを選んでも、作っている間は二重に置かない
        $this->resetRateLimit();
        $u = $this->begin('u@example.com');
        $this->send('POST', '/auth/signup/verify', $this->who($u) + ['code' => $u['code']])->assertOk();
        $ask($u, [])->assertStatus(409);
        $this->assertSame(1, ShopRequest::query()->count());

        // 作れなかった時は、期限のうちなら選び直せる
        ShopRequest::query()->firstOrFail()->forceFill(['status' => 'failed', 'failure' => '店を作れませんでした（作りかけは片付けました）'])->save();
        $this->send('POST', '/auth/signup/status', $this->who($s))->assertOk()->assertJsonPath('step', 'failed')->assertJsonPath('failure', '店を作れませんでした（作りかけは片付けました）');
        $ask($s, ['label' => 'my-shop-2'])->assertStatus(202);
        $this->assertSame(2, ShopRequest::query()->count());
    }

    public function test_mails_and_requests_are_capped_and_the_admin_keeps_its_own_cap(): void
    {
        // 同じ接続元 × 同じアドレスは 1 時間に 3 通。越えても答えは同じ形で、送らないだけ
        foreach (range(1, 4) as $ignored) {
            $answer = $this->send('POST', '/auth/signup/start', ['email' => 'a@example.com'])->assertStatus(202)->json();
            $this->assertSame(['signup', 'token'], array_keys($answer));
        }

        $this->assertSame(3, Mail::queued(ShopSignupMail::class)->count());
        $this->assertSame(3, ShopSignup::query()->count());
        // 行の無い申し込みの ID と印では進めない
        $this->send('POST', '/auth/signup/verify', $answer + ['code' => '123456'])->assertStatus(409);
        // 様子を聞いた答えは、送った時と同じ（回数を越えたかを見分けさせない）。コードの期限を過ぎれば、どちらも無い
        $this->send('POST', '/auth/signup/status', $answer)->assertOk()->assertExactJson(['step' => 'code']);
        $this->send('POST', '/auth/signup/status', ['signup' => '00000000000000000000000000', 'token' => $answer['token']])->assertStatus(404);
        $this->travel(16)->minutes();
        $this->send('POST', '/auth/signup/status', $answer)->assertStatus(404);
        $this->travelBack();

        // 全体の 1 日の数
        $this->resetRateLimit();
        config(['admin.signup.mails_per_day' => 1]);
        $this->send('POST', '/auth/signup/start', ['email' => 'b@example.com'])->assertStatus(202);
        $this->send('POST', '/auth/signup/start', ['email' => 'c@example.com'])->assertStatus(202);
        $this->send('POST', '/auth/signup/start', ['email' => 'c2@example.com'])->assertStatus(202);
        $this->assertSame(4, Mail::queued(ShopSignupMail::class)->count());
        // 全体の上限に達したことは、運営が気づけるように 1 日に 1 回だけ記録する
        $this->assertSame(1, AuditEvent::query()->where('type', 'signup.mail_cap_reached')->count());

        // 1 つの接続元から始められるのは 1 日 20 回まで（1 つの接続元に、全体の上限を使い切らせない）
        $this->resetRateLimit();
        config(['admin.signup.mails_per_day' => 200]);
        $rows = ShopSignup::query()->count();

        foreach (range(1, 22) as $n) {
            $this->assertSame(['signup', 'token'], array_keys(app(ShopSignups::class)->start("day{$n}@example.com", '203.0.113.7')));
            // （1 時間の枠だけ空にする。1 日の枠は残す）
            RateLimiter::clear('shop-signup|source|'.ClientSource::of('203.0.113.7'));
        }

        $this->assertSame($rows + ShopSignups::SOURCE_DAILY_LIMIT, ShopSignup::query()->count());

        // 申し込みの依頼の 1 日の数は、管理画面からの依頼とは別に数える
        $this->resetRateLimit();
        config(['admin.signup.mails_per_day' => 200, 'admin.signup.shops_per_day' => 1, 'admin.shop_requests_per_day' => 1]);
        $provisioning = app(ShopProvisioning::class);
        $provisioning->request('byadmin', '運営の店', 'byadmin.example.test', 'owner@example.com', null);
        $s = $this->begin('d@example.com');
        $this->send('POST', '/auth/signup/verify', $this->who($s) + ['code' => $s['code']])->assertOk();
        $this->send('POST', '/auth/signup/shop', $this->who($s) + ['name' => '店', 'label' => 'first-shop'])->assertStatus(202);
        $this->resetRateLimit();
        $t = $this->begin('e@example.com');
        $this->send('POST', '/auth/signup/verify', $this->who($t) + ['code' => $t['code']])->assertOk();
        $this->send('POST', '/auth/signup/shop', $this->who($t) + ['name' => '店', 'label' => 'second-shop'])->assertStatus(409)->assertJsonPath('message', '今日の申し込みの受け付けは終わりました。明日もう一度お試しください');
        // 断られた申し込みは、依頼に結び付かない（明日選び直せる形のまま）
        $this->assertNull(ShopSignup::query()->findOrFail($t['signup'])->shop_request_id);
        $this->assertSame(['admin', 'signup'], ShopRequest::query()->orderBy('created_at')->pluck('source')->all());

        // 店の数の上限のうち、運営が作る分の余白は申し込みに使わせない
        $this->resetRateLimit();
        config(['admin.signup.shops_per_day' => 5, 'admin.shop_requests_per_day' => 5, 'admin.max_shops' => 200, 'admin.signup.keep_free' => 200]);
        $this->send('POST', '/auth/signup/shop', $this->who($t) + ['name' => '店', 'label' => 'second-shop'])->assertStatus(409)->assertJsonPath('message', 'いまは新しい店の申し込みを受け付けられません');
        $this->assertSame('queued', $provisioning->request('byadmin2', '運営の店 2', 'byadmin2.example.test', 'owner@example.com', null)->status);
    }

    public function test_a_request_that_cannot_reach_the_queue_fails_instead_of_blocking_the_address(): void
    {
        $s = $this->begin('a@example.com');
        $this->send('POST', '/auth/signup/verify', $this->who($s) + ['code' => $s['code']])->assertOk();

        // queue に積めない（Redis に届かないなど）
        $real = $this->app->make(Dispatcher::class);
        $broken = Mockery::mock(Dispatcher::class);
        $broken->shouldReceive('dispatch')->andThrow(new RuntimeException('queue is down'));
        $this->app->instance(Dispatcher::class, $broken);
        $this->send('POST', '/auth/signup/shop', $this->who($s) + ['name' => '店', 'label' => 'my-shop'])->assertStatus(202)->assertJsonPath('step', 'failed');
        $this->app->instance(Dispatcher::class, $real);

        // 依頼は「待っている」のまま残らない: 店の ID・アドレス・そのメールアドレスを塞がず、同じ申し込みで選び直せる
        $failed = ShopRequest::query()->firstOrFail();
        $this->assertSame(['failed', '店を作る準備ができませんでした。お手数ですが、もう一度お試しください'], [$failed->status, $failed->failure]);
        $this->assertNotNull($failed->finished_at);
        $this->assertFalse(app(ShopProvisioning::class)->hasSignupShop(ShopProvisioning::countIndex('a@example.com')));
        $this->send('POST', '/auth/signup/status', $this->who($s))->assertOk()->assertJsonPath('step', 'failed');
        $this->resetRateLimit();
        $this->send('POST', '/auth/signup/shop', $this->who($s) + ['name' => '店', 'label' => 'my-shop'])->assertStatus(202)->assertJsonPath('step', 'queued');
    }

    public function test_it_is_off_unless_the_installer_turns_it_on_in_the_multi_shop_form(): void
    {
        foreach ([['admin.signup.enabled' => false], ['tls.shops' => 'single'], ['tls.shop_domain' => '']] as $off) {
            config(['admin.signup.enabled' => true, 'tls.shops' => 'multi', 'tls.shop_domain' => 'example.test']);
            config($off);
            $this->send('GET', '/auth/signup')->assertOk()->assertExactJson(['enabled' => false]);
            $this->send('POST', '/auth/signup/start', ['email' => 'a@example.com'])->assertStatus(404);
            $this->send('POST', '/auth/signup/verify', ['signup' => str_repeat('0', 26), 'token' => str_repeat('0', 64), 'code' => '123456'])->assertStatus(404);
            $this->send('POST', '/auth/signup/shop', ['signup' => str_repeat('0', 26), 'token' => str_repeat('0', 64), 'name' => '店', 'label' => 'my-shop'])->assertStatus(404);
            $this->send('POST', '/auth/signup/status', ['signup' => str_repeat('0', 26), 'token' => str_repeat('0', 64)])->assertStatus(404);
            $this->resetRateLimit();
        }

        Mail::assertNothingQueued();
        $this->assertSame(0, ShopSignup::query()->count());
        // 既定は無効
        $this->assertFalse((require base_path('config/admin.php'))['signup']['enabled']);
    }

    public function test_the_bot_check_gates_the_start_and_never_sees_the_address(): void
    {
        config(['admin.signup.turnstile.site_key' => '1x00000000000000000000AA', 'admin.signup.turnstile.secret' => 'test-secret']);
        $this->send('GET', '/auth/signup')->assertOk()->assertJsonPath('turnstile_site_key', '1x00000000000000000000AA');

        // 印が無い・Cloudflare が断った・つながらない時は始めない
        Http::fake(function () {
            if ($this->cloudflare === 'down') {
                throw new ConnectionException('down');
            }

            return Http::response($this->cloudflare === 'allow' ? ['success' => true] : ['success' => false, 'error-codes' => ['invalid-input-response']]);
        });
        $this->send('POST', '/auth/signup/start', ['email' => 'a@example.com'])->assertStatus(409);
        Http::assertNothingSent();
        $this->send('POST', '/auth/signup/start', ['email' => 'a@example.com', 'turnstile' => 'bad'])->assertStatus(409);
        Mail::assertNothingQueued();
        $this->assertSame(0, ShopSignup::query()->count());

        $this->cloudflare = 'allow';
        $this->send('POST', '/auth/signup/start', ['email' => 'a@example.com', 'turnstile' => 'good'])->assertStatus(202);
        Mail::assertQueued(ShopSignupMail::class);
        // 送るのは印・秘密の鍵・接続元だけ
        Http::assertSent(fn (ClientRequest $r): bool => $r->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            && array_keys($r->data()) === ['secret', 'response', 'remoteip'] && ! str_contains($r->body(), 'example.com'));

        $this->cloudflare = 'down';
        $this->send('POST', '/auth/signup/start', ['email' => 'b@example.com', 'turnstile' => 'good'])->assertStatus(409);
        $this->assertSame(1, ShopSignup::query()->count());

        // 鍵が片方だけ・形が違う時は、確かめを黙って外さない（通さない）
        $this->cloudflare = 'allow';

        foreach ([['admin.signup.turnstile.secret' => null], ['admin.signup.turnstile.site_key' => null], ['admin.signup.turnstile.site_key' => 'bad key!']] as $broken) {
            config(['admin.signup.turnstile.site_key' => '1x00000000000000000000AA', 'admin.signup.turnstile.secret' => 'test-secret']);
            config($broken);
            $this->resetRateLimit();
            $this->send('GET', '/auth/signup')->assertOk()->assertJsonPath('turnstile_site_key', null);
            $this->send('POST', '/auth/signup/start', ['email' => 'c@example.com', 'turnstile' => 'good'])->assertStatus(409);
        }

        $this->assertSame(1, ShopSignup::query()->count());
        // 鍵をどちらも入れていなければ、確かめなしで通す（既定）
        config(['admin.signup.turnstile.site_key' => null, 'admin.signup.turnstile.secret' => null]);
        $this->resetRateLimit();
        $this->send('POST', '/auth/signup/start', ['email' => 'c@example.com'])->assertStatus(202);
    }

    public function test_unused_signups_are_pruned_after_a_day_and_the_ones_with_a_request_are_kept(): void
    {
        // 依頼に結び付いた申し込み（利用規約に同意した記録）
        $kept = $this->begin('a@example.com');
        $this->send('POST', '/auth/signup/verify', $this->who($kept) + ['code' => $kept['code']])->assertOk();
        $this->send('POST', '/auth/signup/shop', $this->who($kept) + ['name' => '店', 'label' => 'my-shop'])->assertStatus(202);
        // コードを確かめなかった申し込みと、確かめたが店を頼まなかった申し込み
        $this->resetRateLimit();
        $unverified = $this->begin('b@example.com');
        $this->resetRateLimit();
        $idle = $this->begin('c@example.com');
        $this->send('POST', '/auth/signup/verify', $this->who($idle) + ['code' => $idle['code']])->assertOk();

        // 様子を聞ける間（24 時間）は消さない
        $this->travel(23)->hours();
        $this->artisan('admin:prune-signups')->assertSuccessful();
        $this->assertSame(3, ShopSignup::query()->count());

        $this->travel(2)->hours();
        // 後から始めた申し込みは残る
        $this->resetRateLimit();
        $fresh = $this->begin('d@example.com');
        $this->artisan('admin:prune-signups')->expectsOutputToContain('2 件')->assertSuccessful();
        $this->assertEqualsCanonicalizing([$kept['signup'], $fresh['signup']], ShopSignup::query()->pluck('id')->all());
        $this->assertNull(ShopSignup::query()->find($unverified['signup']));
        // 依頼は消えない
        $this->assertSame(1, ShopRequest::query()->count());
    }
}
