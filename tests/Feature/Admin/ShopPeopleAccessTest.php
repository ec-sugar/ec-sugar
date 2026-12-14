<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Http\Middleware\RequireOwner;
use App\Admin\Models\AuditEvent;
use App\Admin\Models\Operator;
use App\Admin\Models\OperatorGrant;
use App\Admin\Services\AccessRuleException;
use App\Admin\Services\OperatorAccess;
use App\Admin\Services\OperatorEnrollments;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Tests\Support\OperatorSession;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * 店の人（ADR 0116）。運営と同じ表に種類 shop で置き、与えられた店の段階だけに届く。
 * 運営全体の経路（メンバー・運営の様子・入っている App）は、どの店の店のオーナーでも届かない。店の人は運営のオーナーにならない（DB でも）。
 * 店の名前・サンプルの片付け・App のデータを消すは、その店の店のオーナー（と運営のオーナー）だけ。その店の最後の店のオーナーは外せない
 */
final class ShopPeopleAccessTest extends TestCase
{
    use DatabaseTruncation;
    use OperatorSession;
    use WithTenants;

    /**
     * 店の外の API で、店の人も届いてよい経路（どれも自分の分だけを返すか、自分の店の段階の中で確かめる）。
     * ここに無い店の外の API は、運営のオーナーだけ（RequireOwner）でなければならない
     */
    private const array SHOP_PEOPLE_MAY_REACH = [
        'GET api/tenants',
        'GET api/agent-tokens',
        'POST api/agent-tokens',
        'DELETE api/agent-tokens/{tokenId}',
        'DELETE api/agent-grants/{grantId}',
        'GET api/oauth-requests/{requestId}',
        'POST api/oauth-requests/{requestId}/deny',
        'POST api/oauth-requests/{requestId}/approve',
        'GET api/login-history',
        'GET api/themes/{theme}/screenshot',
    ];

    private const string FAKE = '01aaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureAdminHost();
        $this->withoutVite();
        $this->tenant('spa');
        $this->tenant('spb');
    }

    protected function tearDown(): void
    {
        $this->deleteTenants();

        parent::tearDown();
    }

    /**
     * 店の人を作り、その店の権限を与えてパスキーで入る
     */
    private function shopPerson(string $email, string $tenant, string $grant = 'owner'): Operator
    {
        $person = Operator::create(['name' => '店主', 'email' => $email]);
        $person->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
        app(OperatorAccess::class)->grant($person, $tenant, $grant, 'test');
        $this->enroll(app(OperatorEnrollments::class)->issue($person, 'test')['token'], $this->newAuthenticator());

        return $person;
    }

    /**
     * @return list<Route>
     */
    private static function centralApiRoutes(): array
    {
        return array_values(array_filter(
            Router::getRoutes()->getRoutes(),
            static fn (Route $r): bool => str_starts_with($r->uri(), 'api/') && ! str_starts_with($r->uri(), 'api/tenants/{tenant}'),
        ));
    }

    private static function key(Route $route): string
    {
        return $route->methods()[0].' '.$route->uri();
    }

    public function test_every_central_route_is_for_operator_owners_unless_listed_and_shop_owners_reach_none_of_them(): void
    {
        $routes = self::centralApiRoutes();
        $this->assertNotEmpty($routes);
        $ownerOnly = [];

        // 機械で: 店の外の API は「運営のオーナーだけ」か「店の人も届いてよい一覧」のどちらか。足した経路が黙って店の人に開かない
        foreach ($routes as $route) {
            if (in_array(self::key($route), self::SHOP_PEOPLE_MAY_REACH, true)) {
                continue;
            }

            $this->assertContains(RequireOwner::class, $route->gatherMiddleware(), self::key($route).' は店の外の API。運営のオーナーだけ（RequireOwner）にするか、店の人も届いてよい理由を書いて一覧に足す');
            $ownerOnly[] = $route;
        }

        // 一覧に書いた経路が今もある（消した経路を一覧に残さない）
        $keys = array_map(self::key(...), $routes);
        foreach (self::SHOP_PEOPLE_MAY_REACH as $listed) {
            $this->assertContains($listed, $keys, "{$listed} はもう無い。一覧から外す");
        }

        // 実際に: ある店の店のオーナーでも、運営のオーナーだけの経路はすべて 403
        $this->shopPerson('ten@example.com', 'spa');
        foreach ($ownerOnly as $route) {
            $uri = '/'.str_replace(['{operatorId}', '{tenantId}'], [self::FAKE, 'spa'], $route->uri());
            $this->send($route->methods()[0], $uri, [])->assertForbidden();
        }
    }

    public function test_a_shop_person_reaches_only_their_shop_and_owns_its_shop_level_operations(): void
    {
        $this->shopPerson('ten@example.com', 'spa');

        $this->send('GET', '/auth/me')->assertOk()->assertJsonPath('operator.kind', 'shop')->assertJsonPath('operator.role', 'staff');
        // 店の一覧は自分の店だけ（店のオーナーの段階はお金の段階として見える）
        $this->send('GET', '/api/tenants')->assertOk()->assertJsonCount(1, 'tenants')->assertJsonPath('tenants.0.id', 'spa')->assertJsonPath('tenants.0.level', 'money')->assertJsonPath('tenants.0.shop_owner', true);
        $this->send('GET', '/api/tenants/spa/overview')->assertOk()->assertJsonPath('tenant.shop_owner', true);
        // ほかの店はあるかどうかも見せない
        $this->send('GET', '/api/tenants/spb/overview')->assertNotFound();
        $this->send('PUT', '/api/tenants/spb/shop-settings/name', ['name' => '乗っ取り'])->assertNotFound();

        // 店のオーナーの操作には届く（その先は直前の再確認）
        $this->send('PUT', '/api/tenants/spa/shop-settings/name', ['name' => '新しい名前'])->assertStatus(423);
        $this->send('DELETE', '/api/tenants/spa/samples')->assertStatus(423);
        $this->send('DELETE', '/api/tenants/spa/plugins/faq/data')->assertStatus(423);
        // お金の操作にも届く（店のオーナーはお金の段階を含む）
        $this->send('POST', '/api/tenants/spa/transactions/'.self::FAKE.'/cancel')->assertStatus(423);
        // 障害の調べ物は運営のオーナーだけ
        $this->send('GET', '/api/tenants/spa/traces/'.self::FAKE)->assertForbidden();
    }

    public function test_money_without_shop_ownership_cannot_do_shop_owner_operations(): void
    {
        $person = $this->shopPerson('kaikei@example.com', 'spa', 'money');
        $this->send('GET', '/api/tenants')->assertJsonPath('tenants.0.level', 'money')->assertJsonPath('tenants.0.shop_owner', false);

        $this->send('POST', '/api/tenants/spa/transactions/'.self::FAKE.'/cancel')->assertStatus(423);
        $this->send('PUT', '/api/tenants/spa/shop-settings/name', ['name' => '新しい名前'])->assertForbidden();
        $this->send('DELETE', '/api/tenants/spa/samples')->assertForbidden();
        $this->send('DELETE', '/api/tenants/spa/plugins/faq/data')->assertForbidden();

        $denied = AuditEvent::query()->where('type', 'operator.tenant_denied')->where('operator_id', $person->id)->latest('sequence')->firstOrFail();
        $this->assertSame(['not_shop_owner', 'spa'], [$denied->data['reason'], $denied->tenant_id]);
    }

    public function test_operator_staff_can_be_a_shop_owner_and_operator_owners_own_every_shop(): void
    {
        // 運営のスタッフ（制作会社の担当者など）にも、1 つの店の店のオーナーを与えられる
        [$staff] = $this->enrolledOperator('tantou@example.com', 'staff');
        $access = app(OperatorAccess::class);
        $access->grant($staff, 'spa', 'owner', 'test');
        $this->send('PUT', '/api/tenants/spa/shop-settings/name', ['name' => '新しい名前'])->assertStatus(423);
        $this->assertTrue($access->ownsShop($staff, 'spa'));
        $this->assertFalse($access->ownsShop($staff, 'spb'));

        $this->send('POST', '/auth/logout')->assertNoContent();
        [$owner] = $this->enrolledOperator('owner@example.com');
        $this->assertTrue($access->ownsShop($owner, 'spa'));
        $this->assertTrue($access->ownsShop($owner, 'spb'));
        $this->send('PUT', '/api/tenants/spb/shop-settings/name', ['name' => '新しい名前'])->assertStatus(423);
    }

    public function test_shop_people_never_become_operator_owners(): void
    {
        [$owner, $authenticator] = $this->enrolledOperator('owner@example.com');
        $person = Operator::create(['name' => '店主', 'email' => 'ten@example.com']);
        $person->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
        $access = app(OperatorAccess::class);

        // 運営のオーナーの画面からも、コマンドからも、サービスからも断る
        $this->reconfirm($owner, $authenticator);
        $this->send('PUT', "/api/members/{$person->id}/role", ['role' => 'owner'])->assertStatus(409)->assertJsonPath('message', '店の人の役割は変えられません（店ごとの権限で、店のオーナーにできます）');
        $this->artisan('operator', ['action' => 'role', 'email' => 'ten@example.com', 'value' => 'owner'])->expectsOutputToContain('店の人の役割は変えられません')->assertFailed();

        try {
            $access->setRole($person, 'owner', 'test', $owner);
            $this->fail('店の人を運営のオーナーにできてしまった');
        } catch (AccessRuleException) {
        }

        // 画面やコマンドの抜けがあっても DB が止める
        try {
            Operator::query()->whereKey($person->id)->update(['role' => 'owner']);
            $this->fail('DB が店の人の運営のオーナーを受け付けた');
        } catch (QueryException $e) {
            $this->assertStringContainsString('operators_shop_people_are_staff', $e->getMessage());
        }

        $reloaded = Operator::query()->findOrFail($person->id);
        $this->assertSame('staff', $reloaded->role);
        $this->assertFalse($reloaded->isOperatorOwner());
    }

    public function test_the_shop_owner_mark_lives_only_on_the_money_level(): void
    {
        $person = Operator::create(['name' => '店主', 'email' => 'ten@example.com']);
        $person->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('operator_grants_owner_has_money');
        OperatorGrant::query()->create(['operator_id' => $person->id, 'tenant_id' => 'spa', 'level' => 'operate', 'owner' => true]);
    }

    public function test_the_last_active_shop_owner_of_a_shop_stays(): void
    {
        $access = app(OperatorAccess::class);
        $first = Operator::create(['name' => '店主', 'email' => 'ten@example.com']);
        $first->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
        $second = Operator::create(['name' => '店長', 'email' => 'tencho@example.com']);
        $second->forceFill(['kind' => Operator::KIND_SHOP, 'role' => 'staff'])->save();
        $access->grant($first, 'spa', 'owner', 'test');

        // 1 人だけの店のオーナーは、下げても外してもいけない
        foreach (['money', 'read', null] as $lower) {
            try {
                $access->grant($first, 'spa', $lower, 'test');
                $this->fail('最後の店のオーナーを外せてしまった');
            } catch (AccessRuleException $e) {
                $this->assertStringContainsString('最後の店のオーナー', $e->getMessage());
            }
        }

        // 止めた店のオーナーは数えない
        $access->grant($second, 'spa', 'owner', 'test');
        $second->forceFill(['disabled_at' => now()])->save();
        $this->expectsLowerToFail($access, $first);

        // ほかに有効な店のオーナーがいれば下げられる。店のオーナーの印だけが外れ、お金の段階は残る
        $second->forceFill(['disabled_at' => null])->save();
        $access->grant($first, 'spa', 'money', 'test');
        $this->assertFalse($access->ownsShop($first, 'spa'));
        $this->assertSame('money', $access->levelFor($first, 'spa'));
        // 別の店の店のオーナーは、この店の数に入らない
        $access->grant($first, 'spb', 'owner', 'test');
        $this->expectsLowerToFail($access, $second);

        $changes = AuditEvent::query()->where('type', 'operator.grant_changed')->orderBy('sequence')->get()->filter(fn (AuditEvent $e): bool => $e->data['operator'] === $first->id && $e->data['tenant'] === 'spa');
        $this->assertSame([[null, 'owner'], ['owner', 'money']], $changes->map(fn (AuditEvent $e): array => [$e->data['from'], $e->data['to']])->values()->all());
    }

    private function expectsLowerToFail(OperatorAccess $access, Operator $operator): void
    {
        try {
            $access->grant($operator, 'spa', 'money', 'test');
            $this->fail('最後の有効な店のオーナーを下げられてしまった');
        } catch (AccessRuleException $e) {
            $this->assertStringContainsString('最後の店のオーナー', $e->getMessage());
        }
    }

    public function test_the_command_creates_a_shop_person_as_the_shop_owner(): void
    {
        $this->artisan('operator', ['action' => 'create', 'email' => 'ten@example.com', '--name' => '店主', '--shop' => 'spa'])
            ->expectsOutputToContain('spa の店のオーナー')->expectsOutputToContain('パスキーの登録 URL')->assertSuccessful();

        $person = Operator::query()->whereEmail('ten@example.com')->firstOrFail();
        $access = app(OperatorAccess::class);
        $this->assertSame([Operator::KIND_SHOP, 'staff'], [$person->kind, $person->role]);
        $this->assertTrue($access->ownsShop($person, 'spa'));
        $this->assertNull($access->levelFor($person, 'spb'));
        $this->assertSame(['spa'], $access->tenantIds($person));

        // 知らない店なら、店の人を作らない
        $this->artisan('operator', ['action' => 'create', 'email' => 'ghost@example.com', '--name' => '店主', '--shop' => 'nothing'])->assertFailed();
        $this->assertFalse(Operator::query()->whereEmail('ghost@example.com')->exists());

        // 店のオーナーはコマンドの grant でも与えられる
        $this->artisan('operator', ['action' => 'grant', 'email' => 'ten@example.com', 'value' => 'spb', 'level' => 'owner'])->assertSuccessful();
        $this->assertTrue($access->ownsShop($person, 'spb'));
    }
}
