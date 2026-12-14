<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Services\OperatorAccess;
use App\Core\Event\Models\DomainEvent;
use App\Core\Theme\Models\ThemeVersion;
use App\Core\Theme\ThemeDefinition;
use App\Core\Theme\ThemeRegistry;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OperatorSession;
use Tests\Support\RegistersSampleTheme;
use Tests\Support\WithTenants;
use Tests\TestCase;

/**
 * 全部の画面に共通の区画（の B）: 外枠が読む区画（お知らせの帯・フッターなど。ページに描く部品が無い区画）は、
 * 管理画面の API が種類の宣言に位置（layout: top か bottom）を付けて出す。自由なページの編集の画面からも直せ、直した値は
 * 同じ改訂でトップの下書きの並びの区画として保存する（ほかの区画は動かない）。公開でどちらもショップに出る。
 * 外枠の区画でない種類・ほかの区画の ID・数の上限・トップでの layout・古い改訂・閲覧の段階は断る。店をまたがない
 */
final class ThemeLayoutSectionsTest extends TestCase
{
    use DatabaseTruncation;
    use OperatorSession;
    use RegistersSampleTheme;
    use WithTenants;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureAdminHost();
        $this->withoutVite();
        $this->registerSampleTheme();
        app(ThemeRegistry::class)->register(new ThemeDefinition('fixed', '決まった並びのテーマ', 2, 'theme-sample', 'x.css', manifest: base_path('tests/Support/Themes/fixed/theme.json')));
    }

    protected function tearDown(): void
    {
        $this->deleteTenants();

        parent::tearDown();
    }

    public function test_the_api_marks_the_layout_sections_and_their_position(): void
    {
        $this->tenant('tla')->forceFill(['theme' => 'default'])->save();
        $this->enrolledOperator();

        // トップ: お知らせの帯は上、フッターは下（最初の並びで、ページに描く最初の区画より前か後ろか）。ページに描く区画には付けない
        $home = $this->send('GET', '/api/tenants/tla/themes/default/pages/home')->assertOk()
            ->assertJsonPath('schema.announcement.layout', 'top')
            ->assertJsonPath('schema.header.layout', 'top')
            ->assertJsonPath('schema.footer.layout', 'bottom')
            ->assertJsonMissingPath('schema.hero.layout')
            ->assertJsonMissingPath('schema.basic_text.layout')
            // トップでは外枠の区画も sections の中にある
            ->assertJsonPath('layout', null);
        $this->assertSame(['announcement', 'header', 'hero', 'products', 'categories', 'promises', 'footer'], array_column($home->json('sections'), 'type'));

        // 自由なページ: 置ける種類には無いが、宣言には位置つきで出し、トップの下書きの外枠の区画を layout で渡す
        $name = $this->freePage('tla');
        $page = $this->send('GET', "/api/tenants/tla/themes/default/pages/{$name}")->assertOk()
            ->assertJsonPath('schema.announcement.layout', 'top')
            ->assertJsonPath('schema.footer.layout', 'bottom')
            ->assertJsonPath('schema.footer.patterns.line', '1 行');
        $this->assertNotContains('announcement', $page->json('page.types'));
        $this->assertSame([['announcement', 'announcement'], ['header', 'header'], ['footer', 'footer']], array_map(static fn (array $s): array => [$s['id'], $s['type']], $page->json('layout')));

        // 見本のテーマ（お知らせの帯だけ）と、決まった並びのテーマ（外枠の区画を分けない）
        $this->send('GET', '/api/tenants/tla/themes/sample/pages/home')->assertOk()
            ->assertJsonPath('schema.announcement.layout', 'top')
            ->assertJsonMissingPath('schema.hero.layout');
        $fixed = $this->send('GET', '/api/tenants/tla/themes/fixed/pages/home')->assertOk();
        $this->assertSame([], array_filter(array_map(static fn (array $s): mixed => $s['layout'] ?? null, $fixed->json('schema'))));
        $this->send('GET', "/api/tenants/tla/themes/fixed/pages/{$name}")->assertOk()->assertJsonPath('layout', []);
    }

    public function test_a_free_page_saves_the_layout_into_the_top_and_publishing_shows_it_everywhere(): void
    {
        $this->tenant('tlb')->forceFill(['theme' => 'default'])->save();
        $this->enrolledOperator();
        $name = $this->freePage('tlb');

        // 先にトップを並べ替えて保存しておく（自由なページから直しても、この並びと値は動かない）
        $home = $this->send('GET', '/api/tenants/tlb/themes/default/pages/home')->assertOk()->json('sections');
        [$announcement, $header, $hero, $products, $categories, $promises, $footer] = $home;
        $hero['values']['heading'] = 'トップの見出し';
        $saved = $this->send('PUT', '/api/tenants/tlb/themes/default/pages/home/draft', ['version_id' => null, 'revision' => 0, 'sections' => [$announcement, $header, $products, $hero, $categories, $promises, $footer]])->assertOk();
        $versionId = (string) $saved->json('version.id');
        $before = $saved->json('sections');

        // 自由なページの保存といっしょに、お知らせの文とフッターのパターンを直す（同じ改訂で 1 回）
        $announcement['values']['text'] = '全部の画面のお知らせ';
        $footer['pattern'] = 'line';
        $page = $this->send('GET', "/api/tenants/tlb/themes/default/pages/{$name}")->assertOk()->json('sections');
        $page[0]['values']['heading'] = 'ページの見出し';
        $result = $this->savePage('tlb', $name, $versionId, 1, $page, [$announcement, $footer])->assertOk()
            ->assertJsonPath('version.revision', 2)
            ->assertJsonPath('layout.0.values.text', '全部の画面のお知らせ')
            ->assertJsonPath('layout.2.pattern', 'line')
            ->assertJsonPath('sections.0.values.heading', 'ページの見出し');
        // 返す枠は、トップの下書きの外枠の区画の全部（送らなかったヘッダーも、そのままの値で）
        $this->assertSame(['announcement', 'header', 'footer'], array_column($result->json('layout'), 'id'));

        // トップの下書き: 外枠の区画だけが変わり、ほかの区画は並びも値もそのまま
        $draft = $this->send('GET', '/api/tenants/tlb/themes/default/pages/home')->assertOk()->json('sections');
        $this->assertSame(array_column($before, 'id'), array_column($draft, 'id'));
        $this->assertSame('全部の画面のお知らせ', $draft[0]['values']['text']);
        $this->assertSame('line', $draft[6]['pattern']);
        $this->assertSame(array_slice($before, 1, 5), array_slice($draft, 1, 5));

        // 記録には外枠の区画の種類（文言は入れない）
        $event = $this->inside('tlb', fn (): array => DomainEvent::query()->where('type', 'theme.draft_saved')->orderByDesc('sequence')->firstOrFail()->payload);
        $this->assertSame(['announcement', 'footer'], $event['layout']);
        $this->assertSame($name, $event['page']);
        $this->assertStringNotContainsString('全部の画面のお知らせ', (string) json_encode($event, JSON_UNESCAPED_UNICODE));

        // 公開する前はショップに出ない。自由なページから公開すると、トップにも自由なページにも出る
        $this->get('http://tlb.localhost/')->assertOk()->assertDontSee('全部の画面のお知らせ');
        tenancy()->end();
        $this->send('POST', "/api/tenants/tlb/themes/default/pages/{$name}/publish", ['version_id' => $versionId, 'revision' => 2])->assertOk()
            ->assertJsonPath('version.unpublished_changes', false);
        foreach (['/', '/pages/about'] as $path) {
            $this->get("http://tlb.localhost{$path}")->assertOk()
                ->assertSee('<p class="bg-ink px-4 py-2 text-center text-xs tracking-[0.06em] text-on-accent" data-test="announcement">全部の画面のお知らせ</p>', false)
                ->assertSee('data-test="footer" data-pattern="line"', false);
            tenancy()->end();
        }
        $this->get('http://tlb.localhost/')->assertSee('トップの見出し');
        tenancy()->end();
    }

    public function test_a_layout_section_missing_from_the_top_is_added_at_its_place(): void
    {
        $this->tenant('tlc')->forceFill(['theme' => 'default'])->save();
        $this->enrolledOperator();
        $name = $this->freePage('tlc');

        // トップからお知らせの帯・ヘッダー・フッター（外枠の区画の全部）を外して保存しておく
        $home = $this->send('GET', '/api/tenants/tlc/themes/default/pages/home')->assertOk()->json('sections');
        $versionId = (string) $this->send('PUT', '/api/tenants/tlc/themes/default/pages/home/draft', ['version_id' => null, 'revision' => 0, 'sections' => array_slice($home, 2, 4)])->assertOk()->json('version.id');

        // 自由なページの枠で足す（ID 無し）。お知らせの帯は先頭、フッターは最後に入る
        $page = $this->send('GET', "/api/tenants/tlc/themes/default/pages/{$name}")->assertOk()->assertJsonPath('layout', [])->json('sections');
        $saved = $this->savePage('tlc', $name, $versionId, 1, $page, [
            ['type' => 'footer', 'pattern' => 'columns'],
            ['type' => 'announcement', 'values' => ['text' => '新しいお知らせ']],
        ])->assertOk();
        $this->assertSame(['announcement', 'footer'], array_column($saved->json('layout'), 'type'));
        $this->assertMatchesRegularExpression('/\A[0-9a-hjkmnp-tv-z]{26}\z/', (string) $saved->json('layout.0.id'));

        $draft = $this->send('GET', '/api/tenants/tlc/themes/default/pages/home')->assertOk()->json('sections');
        $this->assertSame(['announcement', 'hero', 'products', 'categories', 'promises', 'footer'], array_column($draft, 'type'));
        $this->assertSame('columns', $draft[5]['pattern']);
    }

    public function test_the_page_alone_does_not_save_the_top(): void
    {
        $this->tenant('tld')->forceFill(['theme' => 'default'])->save();
        $this->enrolledOperator();
        $name = $this->freePage('tld');
        $page = $this->send('GET', "/api/tenants/tld/themes/default/pages/{$name}")->assertOk();

        // 枠を送らない・変えずに送ると、まだ保存していないトップは保存した形にならない（「公開していない変更」の印も変わらない）
        $saved = $this->savePage('tld', $name, null, 0, $page->json('sections'))->assertOk();
        $this->savePage('tld', $name, (string) $saved->json('version.id'), 1, $page->json('sections'), $page->json('layout'))->assertOk();
        $pages = $this->inside('tld', fn (): array => array_keys(ThemeVersion::query()->sole()->draft['pages']));
        $this->assertSame([$name], $pages);
        $event = $this->inside('tld', fn (): array => DomainEvent::query()->where('type', 'theme.draft_saved')->orderByDesc('sequence')->firstOrFail()->payload);
        $this->assertArrayNotHasKey('layout', $event);
    }

    public function test_what_is_not_a_layout_section_is_refused_and_nothing_changes(): void
    {
        $this->tenant('tle')->forceFill(['theme' => 'default'])->save();
        $this->enrolledOperator();
        $name = $this->freePage('tle');
        $page = $this->send('GET', "/api/tenants/tle/themes/default/pages/{$name}")->assertOk();
        $sections = $page->json('sections');
        [$announcement] = $page->json('layout');
        $versionId = (string) $this->savePage('tle', $name, null, 0, $sections)->assertOk()->json('version.id');

        // ページに描く区画（ヒーロー）は枠から書けない
        $this->savePage('tle', $name, $versionId, 1, $sections, [['id' => 'hero', 'type' => 'hero', 'values' => ['heading' => '書き換え']]])
            ->assertStatus(422)->assertJsonValidationErrors(['layout.0.type']);
        // 外枠の区画の種類で、ほかの区画の ID を指す
        $this->savePage('tle', $name, $versionId, 1, $sections, [['id' => 'hero', 'type' => 'announcement', 'values' => ['text' => '書き換え']]])
            ->assertStatus(422)->assertJsonValidationErrors(['layout.0.id']);
        // もうあるお知らせの帯をもう 1 つ（1 つのページに 1 つまで）
        $this->savePage('tle', $name, $versionId, 1, $sections, [['type' => 'announcement', 'values' => ['text' => '二つ目']]])
            ->assertStatus(422)->assertJsonValidationErrors(['layout.0.type']);
        // 欄の誤りは layout の道筋で
        $this->savePage('tle', $name, $versionId, 1, $sections, [['values' => ['text' => str_repeat('長', 101)]] + $announcement])
            ->assertStatus(422)->assertJsonValidationErrors(['layout.0.values.text']);
        $this->savePage('tle', $name, $versionId, 1, $sections, 'お知らせ')->assertStatus(422)->assertJsonValidationErrors(['layout']);
        // トップでは sections に入れて送る（layout は受けない）
        $home = $this->send('GET', '/api/tenants/tle/themes/default/pages/home')->json('sections');
        $this->send('PUT', '/api/tenants/tle/themes/default/pages/home/draft', ['version_id' => $versionId, 'revision' => 1, 'sections' => $home, 'layout' => [$announcement]])
            ->assertStatus(422)->assertJsonValidationErrors(['layout']);
        // 決まった並びのテーマには外枠の区画が無い
        $this->savePage('tle', $name, null, 0, [], [['type' => 'announcement']], 'fixed')->assertStatus(422)->assertJsonValidationErrors(['layout.0.type']);

        $this->assertSame([1, [$name]], $this->inside('tle', fn (): array => [ThemeVersion::query()->where('theme', 'default')->sole()->revision, array_keys(ThemeVersion::query()->where('theme', 'default')->sole()->draft['pages'])]));
    }

    public function test_an_old_revision_and_read_only_staff_are_refused(): void
    {
        $this->tenant('tlf')->forceFill(['theme' => 'default'])->save();
        $this->enrolledOperator();
        $name = $this->freePage('tlf');
        $page = $this->send('GET', "/api/tenants/tlf/themes/default/pages/{$name}")->assertOk();
        [$announcement, $footer] = $page->json('layout');
        $versionId = (string) $this->savePage('tlf', $name, null, 0, $page->json('sections'))->assertOk()->json('version.id');

        // 別の画面（トップの編集）が先に保存した後の古い改訂は、ページも枠も書かない
        $this->send('PUT', '/api/tenants/tlf/themes/default/pages/home/draft', ['version_id' => $versionId, 'revision' => 1, 'sections' => $this->send('GET', '/api/tenants/tlf/themes/default/pages/home')->json('sections')])->assertOk();
        $announcement['values']['text'] = '古い画面から';
        $this->savePage('tlf', $name, $versionId, 1, $page->json('sections'), [$announcement, $footer])
            ->assertStatus(409)->assertJsonPath('current_revision', 2);
        $this->assertNull($this->inside('tlf', fn (): mixed => ThemeVersion::query()->sole()->draft['pages']['home'][0]['values']['text']));

        // 閲覧の段階は読めるが直せない（別の人として入り直す）
        $this->sessionId = null;
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        [$staff] = $this->enrolledOperator('staff@example.com', 'staff');
        app(OperatorAccess::class)->grant($staff, 'tlf', 'read', 'test');
        $this->send('GET', "/api/tenants/tlf/themes/default/pages/{$name}")->assertOk()->assertJsonPath('layout.0.id', 'announcement');
        $this->savePage('tlf', $name, $versionId, 2, $page->json('sections'), [$announcement])->assertForbidden();
        $this->assertSame(2, $this->inside('tlf', fn (): int => ThemeVersion::query()->sole()->revision));
    }

    public function test_the_layout_stays_inside_the_shop(): void
    {
        $this->tenant('tlg')->forceFill(['theme' => 'default'])->save();
        $this->tenant('tlh')->forceFill(['theme' => 'default'])->save();
        $this->enrolledOperator();
        $name = $this->freePage('tlg');
        $page = $this->send('GET', "/api/tenants/tlg/themes/default/pages/{$name}")->assertOk();
        [$announcement] = $page->json('layout');
        $announcement['values']['text'] = '店 G だけのお知らせ';

        // ほかの店の自由なページの名前では、その店のページが無いので 404（どちらの店にも書かない）
        $this->savePage('tlh', $name, null, 0, $page->json('sections'), [$announcement])->assertNotFound();
        $this->savePage('tlg', $name, null, 0, $page->json('sections'), [$announcement])->assertOk();

        $this->assertSame('店 G だけのお知らせ', $this->inside('tlg', fn (): mixed => ThemeVersion::query()->sole()->draft['pages']['home'][0]['values']['text']));
        $this->assertSame(0, $this->inside('tlh', fn (): int => ThemeVersion::query()->count()));
        $this->send('GET', '/api/tenants/tlh/themes/default/pages/home')->assertOk()->assertJsonPath('sections.0.values.text', null);
    }

    private function freePage(string $tenant): string
    {
        return (string) $this->send('POST', "/api/tenants/{$tenant}/shop-pages", ['title' => '私たちについて', 'slug' => 'about', 'in_nav' => true])->assertCreated()->json('created.name');
    }

    /**
     * @param  array<mixed>  $sections
     * @return TestResponse<Response>
     */
    private function savePage(string $tenant, string $page, ?string $versionId, int $revision, array $sections, mixed $layout = null, string $theme = 'default'): TestResponse
    {
        return $this->send('PUT', "/api/tenants/{$tenant}/themes/{$theme}/pages/{$page}/draft", ['version_id' => $versionId, 'revision' => $revision, 'sections' => $sections]
            + ($layout === null ? [] : ['layout' => $layout]));
    }
}
