<?php

declare(strict_types=1);

namespace Tests\Feature\Plugin;

use App\Admin\Services\OperatorAccess;
use App\Core\Event\Models\DomainEvent;
use App\Core\Listing\Enums\ListingStatus;
use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\ListingVariant;
use App\Core\Listing\Models\Seller;
use App\Core\Listing\Services\ListingService;
use App\Core\Listing\Services\VariantService;
use App\Core\Party\Models\CustomerAccount;
use App\Core\Party\Services\CustomerAccounts;
use App\Core\Plugin\PluginPurgeRefused;
use App\Core\Plugin\Services\PluginDataPurge;
use App\Core\Plugin\Services\PluginStates;
use EcSugar\PluginMemberGroups\GroupListingPanel;
use EcSugar\PluginMemberGroups\Groups;
use EcSugar\PluginMemberGroups\Models\Group;
use EcSugar\PluginMemberGroups\Models\GroupMember;
use EcSugar\PluginMemberGroups\Models\PriceImport;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OperatorSession;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * App「会員グループ」の管理画面（ADR 0114）。App の画面のグループ（作る・名前を変える・削除）・会員を探してグループに入れる・移す・外す
 * （会計の段階と直前の再確認）・名前とメールを出さない・商品の画面の欄（表示する相手と種類 × グループの卸価格。欄の名前は ID から）・
 * 卸価格の CSV（書き出し・取り込みは確認の記録だけ・反映は会計の段階・壊れた行は理由つき）・ほかの店・App のデータを消す
 */
final class MemberGroupsAdminTest extends TestCase
{
    use DatabaseTruncation;
    use OperatorSession;
    use WithTenants;

    private const string APP = 'member-groups';

    private const string BASE = '/api/tenants/mgx/apps/member-groups';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Cache::store()->flush();
        $this->configureAdminHost();
        $this->tenant('mgx', '卸の店');
        $this->tenant('mgy', 'ほかの店');
        $this->inside('mgx', fn () => app(PluginStates::class)->set(self::APP, true, 'test'));
    }

    protected function tearDown(): void
    {
        $this->deleteTenants();
        parent::tearDown();
    }

    public function test_groups_are_created_renamed_and_deleted_and_the_filters_stay_within_the_core_limit(): void
    {
        [$owner, $key] = $this->enrolledOperator();

        $list = $this->send('GET', self::BASE.'/records')->assertOk();
        $this->assertSame(['groups', 'members', 'applications', 'imports'], array_column($list->json('filters'), 'key'));
        $list->assertJsonPath('form.label', 'グループを作る')->assertJsonPath('lookup.label', '会員を探す')
            ->assertJsonPath('export.label', '卸価格の CSV を書き出す')->assertJsonPath('import.label', '卸価格の CSV を取り込む');

        $id = $this->send('POST', self::BASE.'/records', ['values' => ['name' => '卸']])->assertCreated()->json('id');
        $this->send('GET', self::BASE.'/records?filter=groups')->assertOk()->assertJsonPath('rows.0.cells.name', '卸');
        $this->send('PUT', self::BASE."/records/{$id}", ['values' => ['name' => '法人']])->assertOk()->assertJsonPath('record.title', 'グループ「法人」');

        // 形の違う名前・同じ名前は欄の名前つきで断る
        $this->send('POST', self::BASE.'/records', ['values' => ['name' => '']])->assertUnprocessable()->assertJsonValidationErrors('values.name');
        $this->send('POST', self::BASE.'/records', ['values' => ['name' => str_repeat('卸', 41)]])->assertUnprocessable()->assertJsonValidationErrors('values.name');
        $this->send('POST', self::BASE.'/records', ['values' => ['name' => '法人']])->assertUnprocessable()->assertJsonValidationErrors('values.name');

        // 上限（20）まで作れて、その次は断る。絞り込みはグループの数に関わらず 4 つ
        $this->assertSame(20, Groups::MAX_GROUPS);

        for ($i = 2; $i <= Groups::MAX_GROUPS; $i++) {
            $this->send('POST', self::BASE.'/records', ['values' => ['name' => "グループ {$i}"]])->assertCreated();
        }

        $this->send('POST', self::BASE.'/records', ['values' => ['name' => '多すぎる']])->assertUnprocessable()->assertJsonValidationErrors('values.name');
        $this->assertCount(4, $this->send('GET', self::BASE.'/records')->assertOk()->json('filters'));
        $this->inside('mgx', fn () => $this->assertSame(Groups::MAX_GROUPS, Group::query()->count()));

        // グループが 20 でも商品の画面の欄は壊れない（種類 1 つ × 20 グループは 19 を越えるので、表示する相手〔すべての人と 20 のグループ〕と CSV の案内だけ）
        $one = $this->inside('mgx', fn (): Listing => $this->listingWith(['F']));
        $panel = $this->send('GET', "/api/tenants/mgx/listings/{$one->id}/apps")->assertOk()->collect('apps')->firstWhere('plugin', self::APP);
        $this->assertSame(['visibility'], array_column($panel['fields'], 'key'));
        $this->assertCount(Groups::MAX_GROUPS + 1, $panel['fields'][0]['options']);
        $this->assertStringContainsString('CSV', $panel['note']);

        // 削除は取り消せず卸価格も消えるので、会計の段階と直前の再確認
        $action = $this->send('GET', self::BASE."/records/{$id}")->assertOk()->collect('record.actions')->firstWhere('key', 'delete');
        $this->assertTrue($action['money'] && $action['danger']);
        $this->send('POST', self::BASE."/records/{$id}/actions/delete")->assertStatus(423);
        $this->reconfirm($owner, $key);
        $this->send('POST', self::BASE."/records/{$id}/actions/delete")->assertOk()->assertJsonPath('record', null);

        // 会員の残るグループには削除の操作が出ない（押しても同じ 404）
        $other = $this->inside('mgx', function (): string {
            $group = Group::query()->orderBy('position')->firstOrFail();
            app(Groups::class)->join($this->member('shop@example.com')->id, $group->id, 'test');

            return $group->id;
        });
        $this->assertSame([], $this->send('GET', self::BASE."/records/{$other}")->assertOk()->json('record.actions'));
        $this->send('POST', self::BASE."/records/{$other}/actions/delete")->assertNotFound();

        $this->inside('mgx', function () use ($id, $owner): void {
            $this->assertNull(Group::query()->find($id));
            $this->assertSame(['member_group.created', 'member_group.renamed', 'member_group.deleted'], DomainEvent::query()->where('aggregate_id', $id)->orderBy('sequence')->pluck('type')->all());
            $this->assertSame($owner->actor(), DomainEvent::query()->where('type', 'member_group.deleted')->sole()->actor);
        });
    }

    public function test_a_member_is_found_and_put_in_moved_and_removed_at_the_money_level_without_showing_the_email(): void
    {
        [$owner, $key] = $this->enrolledOperator();
        [$account, $wholesale, $corporate] = $this->inside('mgx', function (): array {
            $groups = app(Groups::class);

            return [$this->member('buyer@example.com'), $groups->create('卸', 'test')->id, $groups->create('法人', 'test')->id];
        });
        $tail = strtoupper(substr($account->id, -8));

        // 会員はメール・お客さんの ID・会員の ID の末尾 8 文字で探せる。答えは 1 件の ID だけ
        foreach (['buyer@example.com', $account->id, $tail, "会員 {$tail}"] as $input) {
            $this->send('POST', self::BASE.'/lookup', ['input' => $input])->assertOk()->assertExactJson(['id' => $account->id]);
        }

        // 会員でないお客さん・知らない入力は断る（どちらも同じ文）
        $guest = $this->inside('mgx', fn (): string => app(CustomerAccounts::class)->forEmail('guest@example.com', 'test')->id);

        foreach (['guest@example.com', $guest, 'nobody@example.com', 'ZZZZ'] as $input) {
            $this->send('POST', self::BASE.'/lookup', ['input' => $input])->assertStatus(409);
        }

        $this->send('GET', self::BASE."/records/{$guest}")->assertNotFound();

        // 1 件の画面: 名前とメールは出さず、追加はお金の印つき（単価が変わる）
        $record = $this->send('GET', self::BASE."/records/{$account->id}")->assertOk();
        $this->assertStringNotContainsString('buyer@example.com', (string) $record->getContent());
        $this->assertSame("会員 {$tail} のグループ", $record->json('record.title'));
        $join = $record->collect('record.actions')->firstWhere('key', 'join');
        $this->assertTrue($join['money']);
        $this->assertSame([$wholesale, $corporate], array_column($join['form']['fields'][0]['options'], 0));

        // 再確認の前は 423。形の違うグループは欄の名前つきで断る
        $this->send('POST', self::BASE."/records/{$account->id}/actions/join", ['values' => ['group' => $wholesale]])->assertStatus(423);
        $this->reconfirm($owner, $key);
        $this->send('POST', self::BASE."/records/{$account->id}/actions/join", ['values' => ['group' => strtolower((string) Str::ulid())]])->assertUnprocessable();
        $this->send('POST', self::BASE."/records/{$account->id}/actions/join", ['values' => ['group' => $wholesale]])->assertOk()->assertJsonPath('record.facts.2.value', '卸');

        // 会員の一覧（どのグループの会員も 1 つ。ID の末尾・お客さんの画面へのリンク・グループの名前だけ）
        $list = $this->send('GET', self::BASE.'/records?filter=members')->assertOk();
        $list->assertJsonPath('rows.0.id', $account->id)->assertJsonPath('rows.0.cells.name', "会員 {$tail}")->assertJsonPath('rows.0.cells.customer.kind', 'customer')
            ->assertJsonPath('rows.0.cells.group', '卸');
        $this->assertStringNotContainsString('buyer@example.com', (string) $list->getContent());
        $this->assertSame(1, $list->collect('filters')->firstWhere('key', 'members')['count']);

        // 移す・外す
        $this->send('POST', self::BASE."/records/{$account->id}/actions/join", ['values' => ['group' => $corporate]])->assertOk()->assertJsonPath('record.facts.2.value', '法人');
        $this->send('POST', self::BASE."/records/{$account->id}/actions/leave")->assertOk()->assertJsonPath('record.facts.2.value', 'グループなし');

        $this->inside('mgx', function () use ($account, $owner): void {
            $this->assertNull(GroupMember::query()->find($account->id));
            $events = DomainEvent::query()->where('aggregate_id', $account->id)->where('type', 'like', 'member_group.%')->orderBy('sequence')->get();
            $this->assertSame(['member_group.member_joined', 'member_group.member_joined', 'member_group.member_left'], $events->pluck('type')->all());
            $this->assertSame([$owner->actor()], $events->pluck('actor')->unique()->values()->all());
            $this->assertStringNotContainsString('buyer@', json_encode($events->pluck('payload')->all(), JSON_THROW_ON_ERROR));
        });

        // ほかの店からは、その店で App を使っていても見つからない
        $this->inside('mgy', fn () => app(PluginStates::class)->set(self::APP, true, 'test'));
        $this->send('GET', "/api/tenants/mgy/apps/member-groups/records/{$account->id}")->assertNotFound();
        $this->send('POST', '/api/tenants/mgy/apps/member-groups/lookup', ['input' => $account->id])->assertStatus(409);
    }

    public function test_staff_need_the_money_level_to_put_a_member_in_a_group_and_operate_to_find_one(): void
    {
        [$account, $wholesale] = $this->inside('mgx', fn (): array => [$this->member('buyer@example.com'), app(Groups::class)->create('卸', 'test')->id]);
        [$staff, $key] = $this->enrolledOperator('staff@example.com', 'staff');
        $access = app(OperatorAccess::class);

        $access->grant($staff, 'mgx', 'read', 'test');
        $this->send('POST', self::BASE.'/lookup', ['input' => $account->id])->assertForbidden();
        $this->send('POST', self::BASE.'/records', ['values' => ['name' => '法人']])->assertForbidden();

        $access->grant($staff, 'mgx', 'operate', 'test');
        $this->send('POST', self::BASE.'/lookup', ['input' => $account->id])->assertOk();
        $this->send('POST', self::BASE.'/records', ['values' => ['name' => '法人']])->assertCreated();
        $this->reconfirm($staff, $key);
        $this->send('POST', self::BASE."/records/{$account->id}/actions/join", ['values' => ['group' => $wholesale]])->assertForbidden();
        $this->inside('mgx', fn () => $this->assertSame(0, GroupMember::query()->count()));

        $access->grant($staff, 'mgx', 'money', 'test');
        $this->send('POST', self::BASE."/records/{$account->id}/actions/join", ['values' => ['group' => $wholesale]])->assertOk();
        $this->inside('mgx', fn () => $this->assertSame($wholesale, GroupMember::query()->findOrFail($account->id)->group_id));
    }

    public function test_the_listing_panel_has_the_visibility_and_a_price_per_variant_and_group_with_stable_names(): void
    {
        $this->enrolledOperator();
        $listing = $this->inside('mgx', fn (): Listing => $this->listingWith(['M', 'L']));
        $path = "/api/tenants/mgx/listings/{$listing->id}/apps";

        // グループが無い時は、表示する相手（すべての人だけ）と案内
        $app = $this->send('GET', $path)->assertOk()->collect('apps')->firstWhere('plugin', self::APP);
        $this->assertSame(['visibility'], array_column($app['fields'], 'key'));
        $this->assertStringContainsString('まだグループがありません', $app['note']);

        [$wholesale, $corporate, $variants] = $this->inside('mgx', fn (): array => [
            app(Groups::class)->create('卸', 'test'), app(Groups::class)->create('法人', 'test'),
            ListingVariant::query()->where('listing_id', $listing->id)->orderBy('position')->get()->all(),
        ]);
        $keys = [];

        foreach ($variants as $variant) {
            foreach ([$wholesale, $corporate] as $group) {
                $keys[] = GroupListingPanel::key($variant->id, $group->id);
            }
        }

        $app = $this->send('GET', $path)->assertOk()->collect('apps')->firstWhere('plugin', self::APP);
        $this->assertSame(['visibility', ...$keys], array_column($app['fields'], 'key'));
        $this->assertSame('M・卸 の卸価格（円）', $app['fields'][1]['label']);
        $this->assertStringContainsString('定価 ¥4,800', $app['fields'][1]['help']);
        $this->assertSame(['everyone', $wholesale->id, $corporate->id], array_keys($app['fields'][0]['options']));

        // 卸価格と表示する相手を保存する（記録は変えた欄だけ）
        $saved = $this->send('PUT', "{$path}/member-groups", ['values' => ['visibility' => $wholesale->id, $keys[0] => '3200', $keys[3] => '3500']])->assertOk()->json('app');
        $this->assertSame(['visibility' => $wholesale->id, $keys[0] => '3200', $keys[1] => null, $keys[2] => null, $keys[3] => '3500'], $saved['values']);
        $this->assertStringContainsString('「卸」の会員だけに表示しています', $saved['note']);

        // 形の違う額（0 円・数字でない・9 桁）は欄の名前つきで断り、同じ保存の表示する相手も変えない（1 つのトランザクション）
        foreach (['0', '12a', '123456789', '-5'] as $wrong) {
            $this->send('PUT', "{$path}/member-groups", ['values' => ['visibility' => 'everyone', $keys[1] => $wrong]])->assertUnprocessable()->assertJsonValidationErrors("values.{$keys[1]}");
        }

        // 知らない欄・知らないグループ（選択肢に無い）も断る
        $this->send('PUT', "{$path}/member-groups", ['values' => ['p_000000000000_00000000' => '100']])->assertUnprocessable()->assertJsonValidationErrors('values');
        $this->send('PUT', "{$path}/member-groups", ['values' => ['visibility' => strtolower((string) Str::ulid())]])->assertUnprocessable()->assertJsonValidationErrors('values.visibility');

        // グループを足して種類の並びを変えても、前の欄は同じ名前のまま
        $this->inside('mgx', function () use ($variants): void {
            app(Groups::class)->create('小売', 'test');
            ListingVariant::query()->whereKey($variants[0]->id)->update(['position' => 9]);
        });
        $fields = array_column($this->send('GET', $path)->assertOk()->collect('apps')->firstWhere('plugin', self::APP)['fields'], 'key');
        $this->assertSame([], array_diff($keys, $fields));

        $this->inside('mgx', function () use ($listing, $wholesale, $corporate, $variants): void {
            $this->assertSame($wholesale->id, app(Groups::class)->visibility($listing->id));
            $this->assertEquals([$variants[0]->id => [$wholesale->id => 3200], $variants[1]->id => [$corporate->id => 3500]], app(Groups::class)->pricesOfListing($listing->id));
            $this->assertSame(2, DomainEvent::query()->where('type', 'member_group.price_set')->count());
            $this->assertSame(1, DomainEvent::query()->where('type', 'member_group.listing_restricted')->count());
        });

        // 種類 × グループが 19 を越える商品は表示する相手だけ（案内で CSV を勧める）
        $many = $this->inside('mgx', fn (): Listing => $this->listingWith(['1', '2', '3', '4', '5', '6', '7']));
        $app = $this->send('GET', "/api/tenants/mgx/listings/{$many->id}/apps")->assertOk()->collect('apps')->firstWhere('plugin', self::APP);
        $this->assertSame(['visibility'], array_column($app['fields'], 'key'));
        $this->assertStringContainsString('CSV', $app['note']);
    }

    public function test_the_price_csv_is_exported_and_an_import_changes_nothing_until_it_is_applied_at_the_money_level(): void
    {
        [$owner, $key] = $this->enrolledOperator();
        [$listing, $variants, $wholesale] = $this->inside('mgx', function (): array {
            $listing = $this->listingWith(['M', 'L'], '=HYPERLINK("http://evil.example","見る")');
            $variants = ListingVariant::query()->where('listing_id', $listing->id)->orderBy('position')->get()->all();
            $wholesale = app(Groups::class)->create('卸', 'test');
            app(Groups::class)->setPrice($variants[0], $wholesale->id, 3200, 'test');

            return [$listing, $variants, $wholesale];
        });

        // 書き出し: UTF-8（BOM つき）。式として読まれる商品名は無害にする
        $body = (string) $this->send('POST', self::BASE.'/export', ['values' => ['target' => 'all', 'part' => 'p1']])->assertOk()->getContent();
        $this->assertStringStartsWith("\u{FEFF}商品ID,種類ID,商品名,種類,品番,定価,卸価格（卸）\r\n", $body);
        $this->assertStringContainsString("{$listing->id},{$variants[0]->id},\"'=HYPERLINK(\"\"http://evil.example\"\",\"\"見る\"\")\",M,,4800,3200\r\n", $body);
        $this->assertStringContainsString("{$listing->id},{$variants[1]->id},", $body);

        // 取り込み: 変える行・空（卸価格なし）・形の違う額・知らない種類・形の違う ID・同じ種類の 2 行目
        $unknown = strtolower((string) Str::ulid());
        $csv = "種類ID,卸価格（卸）\n{$variants[0]->id},\n{$variants[1]->id},\"3,900\"\n{$variants[1]->id},3000\n{$unknown},100\nxyz,100\n";
        $id = $this->upload('mgx', $csv)->assertCreated()->json('id');
        $this->inside('mgx', fn () => $this->assertSame([$variants[0]->id => [$wholesale->id => 3200]], app(Groups::class)->pricesOfListing($listing->id)));

        $record = $this->send('GET', self::BASE."/records/{$id}")->assertOk()->json('record');
        $facts = array_column($record['facts'], 'value', 'label');
        $this->assertSame([5, 2, 0, 3], [$facts['CSV の行'], $facts['反映する卸価格'], $facts['変わらない行'], $facts['反映しない行']]);
        $this->assertSame(['¥3,200', '卸価格なし'], [$record['tables'][0]['rows'][0]['cells']['before'], $record['tables'][0]['rows'][0]['cells']['after']]);
        $this->assertSame(['同じ種類の行が前にあります', '種類が見つかりません（削除した種類か、ほかのお店の種類です）', '種類ID の形が違います'], array_column(array_column($record['tables'][1]['rows'], 'cells'), 'reason'));
        $actions = array_column($record['actions'], null, 'key');
        $apply = $actions['apply'];
        $this->assertTrue($apply['money']);
        $this->assertFalse($actions['discard']['money']);

        // 反映は直前の再確認の後だけ
        $this->send('POST', self::BASE."/records/{$id}/actions/apply")->assertStatus(423);
        $this->reconfirm($owner, $key);
        $this->send('POST', self::BASE."/records/{$id}/actions/apply")->assertOk()->assertJsonPath('record.facts.0.value.label', '反映した');
        $this->send('POST', self::BASE."/records/{$id}/actions/apply")->assertNotFound();

        $this->inside('mgx', function () use ($listing, $variants, $wholesale, $owner): void {
            $this->assertSame([$variants[1]->id => [$wholesale->id => 3900]], app(Groups::class)->pricesOfListing($listing->id));
            $this->assertSame(3, DomainEvent::query()->where('type', 'member_group.price_set')->count());
            $this->assertSame(['applied' => 2, 'skipped' => 0], DomainEvent::query()->where('type', 'member_group.prices_applied')->sole()->payload);
            $this->assertSame($owner->actor(), DomainEvent::query()->where('type', 'member_group.prices_applied')->sole()->actor);
        });

        // 取り込んだ後に商品の画面で変えた卸価格は、反映の時に飛ばす。「今のまま」の空の欄は変えない
        $second = $this->upload('mgx', "種類ID,卸価格（卸）\n{$variants[0]->id},2800\n{$variants[1]->id},\n", 'keep')->assertCreated()->json('id');
        $this->inside('mgx', fn () => app(Groups::class)->setPrice($variants[0], $wholesale->id, 2900, 'test'));
        $this->send('POST', self::BASE."/records/{$second}/actions/apply")->assertOk();
        $this->inside('mgx', function () use ($listing, $variants, $wholesale): void {
            $this->assertEquals([$variants[0]->id => [$wholesale->id => 2900], $variants[1]->id => [$wholesale->id => 3900]], app(Groups::class)->pricesOfListing($listing->id));
        });
        $this->inside('mgx', fn () => $this->assertSame('changed', PriceImport::query()->findOrFail($second)->lines()->sole()->reason));

        // 取りやめは会計の段階でなくてよく、卸価格を変えない
        $third = $this->upload('mgx', "種類ID,卸価格（卸）\n{$variants[1]->id},100\n")->assertCreated()->json('id');
        $this->send('POST', self::BASE."/records/{$third}/actions/discard")->assertOk()->assertJsonPath('record.facts.0.value.label', '取りやめた');
        $this->inside('mgx', fn () => $this->assertSame(3900, app(Groups::class)->prices($wholesale->id, [$variants[1]->id])[$variants[1]->id]));
    }

    public function test_broken_files_are_refused_before_anything_is_written_and_another_shops_variants_are_not_found(): void
    {
        $this->enrolledOperator();
        $variant = $this->inside('mgx', function (): ListingVariant {
            app(Groups::class)->create('卸', 'test');

            return ListingVariant::query()->where('listing_id', $this->listingWith(['M'])->id)->firstOrFail();
        });

        // 列が無い・知らないグループの列・同じ列が 2 つ・行が無い・多すぎる・空の欄の扱いが違う
        $this->upload('mgx', "商品ID,定価\n{$variant->listing_id},4800\n")->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload('mgx', "種類ID,卸価格（法人）\n{$variant->id},100\n")->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload('mgx', "種類ID,卸価格（卸）,卸価格(卸)\n{$variant->id},100,200\n")->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload('mgx', "種類ID,卸価格（卸）\n")->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload('mgx', "種類ID,卸価格（卸）\n".str_repeat("{$variant->id},100\n", 2001))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload('mgx', "種類ID,卸価格（卸）\n{$variant->id},100\n", 'nope')->assertUnprocessable()->assertJsonValidationErrors('values.blank');
        $this->inside('mgx', fn () => $this->assertSame(0, PriceImport::query()->count()));

        // Shift_JIS でも読む。全角の数字と「円」は読み、¥ の付いた額も読む
        $sjis = mb_convert_encoding("種類ID,卸価格（卸）\n{$variant->id},１，２００円\n", 'CP932', 'UTF-8');
        $id = $this->upload('mgx', $sjis)->assertCreated()->json('id');
        $this->assertSame('¥1,200', $this->send('GET', self::BASE."/records/{$id}")->assertOk()->json('record.tables.0.rows.0.cells.after'));

        // ほかの店の種類は、その店の取り込みでは見つからない（店の DB をまたがない）
        $this->inside('mgy', function (): void {
            app(PluginStates::class)->set(self::APP, true, 'test');
            app(Groups::class)->create('卸', 'test');
        });
        $other = $this->upload('mgy', "種類ID,卸価格（卸）\n{$variant->id},100\n")->assertCreated()->json('id');
        $this->send('GET', "/api/tenants/mgy/apps/member-groups/records/{$other}")->assertOk()->assertJsonPath('record.tables.0.rows.0.cells.reason', '種類が見つかりません（削除した種類か、ほかのお店の種類です）');
        $this->send('GET', self::BASE."/records/{$other}")->assertNotFound();

        // グループが無い店は書き出さない
        $this->inside('mgy', fn () => Group::query()->delete());
        $this->send('POST', '/api/tenants/mgy/apps/member-groups/export', ['values' => ['target' => 'all', 'part' => 'p1']])->assertUnprocessable()->assertJsonValidationErrors('values.target');
    }

    public function test_the_data_is_purged_only_after_the_active_group_only_products_are_hidden(): void
    {
        $this->inside('mgx', function (): void {
            $groups = app(Groups::class);
            $group = $groups->create('卸', 'test');
            $listing = $this->listingWith(['M']);
            $groups->setVisibility($listing, $group->id, 'test');
            $groups->setPrice(ListingVariant::query()->where('listing_id', $listing->id)->firstOrFail(), $group->id, 3000, 'test');
            $groups->join($this->member('buyer@example.com')->id, $group->id, 'test');
            app(PluginStates::class)->set(self::APP, false, 'test');

            // 公開中のグループだけの商品が残る間は断る（消すと誰にでも見えるため）
            try {
                app(PluginDataPurge::class)->purge(self::APP, 'test');
                $this->fail('公開中のグループだけの商品があるのに消した');
            } catch (PluginPurgeRefused $e) {
                $this->assertStringContainsString('公開中の商品が 1 点', $e->getMessage());
            }

            $this->assertSame(1, Group::query()->count());
            Listing::query()->whereKey($listing->id)->update(['status' => ListingStatus::Draft->value]);
            $purged = app(PluginDataPurge::class)->purge(self::APP, 'test');
            $this->assertEquals(['member_groups_applications' => 0, 'member_groups_import_lines' => 0, 'member_groups_imports' => 0, 'member_groups_prices' => 1, 'member_groups_listings' => 1, 'member_groups_members' => 1, 'member_groups_groups' => 1], $purged->rows);
            $this->assertNotNull(Listing::query()->find($listing->id));
        });
    }

    // --- 補助 ---

    private function member(string $email): CustomerAccount
    {
        $account = app(CustomerAccounts::class)->forEmail($email, 'test');
        CustomerAccount::query()->whereKey($account->id)->update(['member_since' => now()]);

        return CustomerAccount::query()->findOrFail($account->id);
    }

    /**
     * 種類（サイズ）のある商品（定価 4,800 円）
     *
     * @param  list<string>  $sizes
     */
    private function listingWith(array $sizes, string $title = 'エプロン'): Listing
    {
        $listing = app(ListingService::class)->create(Seller::query()->firstOrFail(), 'product', ['title' => $title, 'unit_amount' => 4800, 'status' => ListingStatus::Active]);

        return app(VariantService::class)->define($listing, $listing->version, [['name' => 'サイズ', 'values' => $sizes]]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function upload(string $shop, string $content, string $blank = 'clear'): TestResponse
    {
        return $this->send('POST', "/api/tenants/{$shop}/apps/member-groups/imports", [
            'file' => UploadedFile::fake()->createWithContent('prices.csv', $content),
            'values' => ['blank' => $blank],
        ]);
    }
}
