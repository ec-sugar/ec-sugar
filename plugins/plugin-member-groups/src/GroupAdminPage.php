<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups;

use App\Core\Event\Models\DomainEvent;
use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\ListingVariant;
use App\Core\Money\Money;
use App\Core\Party\Models\CustomerAccount;
use App\Core\Party\Services\CustomerAccounts;
use App\Core\Plugin\AdminPage\AdminAction;
use App\Core\Plugin\AdminPage\AdminActionRefused;
use App\Core\Plugin\AdminPage\AdminAttention;
use App\Core\Plugin\AdminPage\AdminColumn;
use App\Core\Plugin\AdminPage\AdminCsv;
use App\Core\Plugin\AdminPage\AdminFact;
use App\Core\Plugin\AdminPage\AdminField;
use App\Core\Plugin\AdminPage\AdminFilter;
use App\Core\Plugin\AdminPage\AdminRecord;
use App\Core\Plugin\AdminPage\AdminRecordNotFound;
use App\Core\Plugin\AdminPage\AdminRow;
use App\Core\Plugin\AdminPage\AdminRows;
use App\Core\Plugin\AdminPage\AdminTable;
use App\Core\Plugin\AdminPage\CellType;
use App\Core\Plugin\AdminPage\FieldType;
use App\Core\Plugin\Contracts\AdminActionInputHandler;
use App\Core\Plugin\Contracts\AdminExportHandler;
use App\Core\Plugin\Contracts\AdminFormHandler;
use App\Core\Plugin\Contracts\AdminImportHandler;
use App\Core\Plugin\Contracts\AdminLookupHandler;
use App\Core\Plugin\Contracts\AdminPageHandler;
use Carbon\CarbonImmutable;
use EcSugar\PluginMemberGroups\Models\Group;
use EcSugar\PluginMemberGroups\Models\GroupApplication;
use EcSugar\PluginMemberGroups\Models\GroupListing;
use EcSugar\PluginMemberGroups\Models\GroupMember;
use EcSugar\PluginMemberGroups\Models\PriceImport;
use EcSugar\PluginMemberGroups\Models\PriceImportLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 管理画面の「会員グループ」（ADR 0051 の App の画面。ADR 0114）。1 つの画面に 4 つの記録を並べる（どれも ID は ULID で重ならない）:
 *
 * - グループ（絞り込み「グループ」）: 作る・名前を変える（足す・直すの欄。運用の段階）、削除する（取り消せない・卸価格も消えるので会計の段階）
 * - 会員（絞り込み「会員」。どのグループの会員も 1 つの一覧で、グループの名前の列つき）: 1 人の画面で、グループに入れる・移す・外す（単価が変わるので会計の段階。会員ランクの手動の変更と同じ印）。
 *   入れる会員は一覧の上の「会員を探す」（核の AdminLookupHandler）で、メール・お客さんの ID・会員の ID の末尾 8 文字から開く（答えは 1 件の ID だけで、メールは画面に出さない）
 * - 法人・卸のお申し込み（絞り込み「審査待ち」。ApplicationAdmin）: 承認してグループに入れる（会計の段階）・お断りする
 * - 卸価格の CSV の取り込み（絞り込み「卸価格の CSV の取り込み」）: 書き出し（AdminExportHandler）と取り込み（AdminImportHandler）。取り込みは確認待ちの記録を作るだけで、
 *   1 件の画面で中身を見て「反映する」を押すと変わる（会計の段階）
 *
 * 名前・メール・住所・電話は返さない（会員は台帳の ID の末尾 8 文字と、核の「お客さん」の画面へのリンク。会員ランクと同じ）
 */
final class GroupAdminPage implements AdminActionInputHandler, AdminExportHandler, AdminFormHandler, AdminImportHandler, AdminLookupHandler, AdminPageHandler
{
    private const string ZONE = 'Asia/Tokyo';

    private const int TABLE_ROWS = 200;

    public function title(): string
    {
        return '会員グループ';
    }

    public function filters(): array
    {
        // 絞り込みはグループの数に関わらず 4 つ（グループごとの会員の絞り込みは、会員の一覧のグループの列にまとめた）
        return [
            new AdminFilter('groups', 'グループ', Group::query()->count()),
            new AdminFilter('members', '会員', GroupMember::query()->count()),
            new AdminFilter('applications', '審査待ち', app(Applications::class)->pendingCount()),
            new AdminFilter('imports', '卸価格の CSV の取り込み', PriceImport::query()->count()),
        ];
    }

    public function attention(): array
    {
        return [
            new AdminAttention('applications', '審査待ちの法人・卸のお申し込み', 'お客さんがマイページから送ったお申し込みです。内容を確認して、「承認してグループに入れる」か「お断りする」を選んでください。', app(Applications::class)->pendingCount(), 'warn'),
            new AdminAttention('imports', '確認待ちの卸価格の取り込み', '取り込んだ CSV の中身を確認して、「反映する」を押してください。', PriceImport::query()->where('status', 'pending')->count(), 'warn'),
        ];
    }

    public function columns(): array
    {
        return [
            new AdminColumn('name', '名前', CellType::Text),
            new AdminColumn('customer', 'お客さん', CellType::Link),
            new AdminColumn('group', 'グループ', CellType::Text),
            new AdminColumn('state', '状態', CellType::Status),
            new AdminColumn('detail', '内容', CellType::Text),
            new AdminColumn('at', '日時', CellType::DateTime),
        ];
    }

    public function rows(string $filter, int $page, int $perPage): AdminRows
    {
        if ($filter === 'groups') {
            $groups = self::groups();
            $counts = self::counts();

            return new AdminRows(array_map(static fn (Group $g): AdminRow => new AdminRow($g->id, [
                'name' => $g->name,
                'detail' => self::summary($g, $counts),
                'at' => $g->created_at,
            ]), array_slice($groups, ($page - 1) * $perPage, $perPage)), count($groups));
        }

        if ($filter === 'imports') {
            $total = PriceImport::query()->count();
            $imports = PriceImport::query()->orderByDesc('created_at')->orderByDesc('id')->forPage($page, $perPage)->get();

            return new AdminRows($imports->map(static fn (PriceImport $i): AdminRow => new AdminRow($i->id, [
                'name' => '取り込み '.self::time($i->created_at),
                'state' => self::importStatus($i),
                'detail' => ($i->status === 'applied' ? "反映した卸価格 {$i->applied_count} 件" : "反映する卸価格 {$i->ready_count} 件")."・反映しない行 {$i->skipped_count} 行",
                'at' => $i->created_at,
            ]))->values()->all(), $total);
        }

        if ($filter === 'applications') {
            return ApplicationAdmin::rows($page, $perPage);
        }

        if ($filter !== 'members') {
            return new AdminRows([], 0);
        }

        // どのグループの会員も 1 つの一覧で（グループに入れた・移した新しい順。グループの名前の列つき）
        $query = DB::table('member_groups_members')
            ->join('customer_accounts', 'customer_accounts.id', '=', 'member_groups_members.customer_account_id')
            ->join('member_groups_groups', 'member_groups_groups.id', '=', 'member_groups_members.group_id');
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('member_groups_members.updated_at')->orderBy('customer_accounts.id')->forPage($page, $perPage)
            ->get(['customer_accounts.id', 'customer_accounts.member_since', 'customer_accounts.disabled_at', 'customer_accounts.merged_into_id', 'member_groups_members.updated_at', 'member_groups_groups.name AS group_name']);

        return new AdminRows($rows->map(static fn (object $r): AdminRow => new AdminRow((string) $r->id, [
            'name' => self::memberName((string) $r->id),
            'customer' => self::customerLink((string) $r->id),
            'group' => mb_substr((string) $r->group_name, 0, 40),
            'state' => self::memberStatus($r->member_since !== null && $r->disabled_at === null && $r->merged_into_id === null),
            'at' => is_string($r->updated_at) ? CarbonImmutable::parse($r->updated_at) : null,
        ]))->values()->all(), $total);
    }

    public function record(string $id): ?AdminRecord
    {
        $id = strtolower($id);
        $group = Group::query()->find($id);

        if ($group !== null) {
            return self::groupRecord($group);
        }

        $import = PriceImport::query()->find($id);

        if ($import !== null) {
            return self::importRecord($import);
        }

        $application = GroupApplication::query()->find($id);

        if ($application !== null) {
            return ApplicationAdmin::record($application, self::groups());
        }

        $account = CustomerAccount::query()->find($id);

        return $account === null || (! self::eligible($account) && ! GroupMember::query()->whereKey($account->id)->exists()) ? null : self::memberRecord($account);
    }

    public function act(string $id, string $action, string $actor): void
    {
        $id = strtolower($id);

        self::refusing(static function () use ($id, $action, $actor): void {
            match ($action) {
                'delete' => app(Groups::class)->delete($id, $actor),
                'leave' => app(Groups::class)->leave($id, $actor),
                'apply' => app(PriceImports::class)->apply($id, $actor),
                'discard' => app(PriceImports::class)->discard($id, $actor),
                'decline' => app(Applications::class)->decline($id, $actor),
                default => throw new AdminRecordNotFound,
            };
        });
    }

    public function actWith(string $id, string $action, array $values, string $actor): void
    {
        if ($action !== 'join' && $action !== 'approve') {
            throw new AdminRecordNotFound;
        }

        $group = is_string($values['group'] ?? null) ? Group::query()->find(strtolower($values['group'])) : null;

        if ($group === null) {
            throw new AdminActionRefused('グループを選び直してください。');
        }

        // 承認（お申し込み）とグループに入れる（会員）。どちらも単価が変わるので money の印つきの操作
        self::refusing(static function () use ($id, $action, $group, $actor): void {
            $action === 'approve'
                ? app(Applications::class)->approve(strtolower($id), $group->id, $actor)
                : app(Groups::class)->join(strtolower($id), $group->id, $actor);
        });
    }

    // --- グループを作る・名前を変える（AdminFormHandler） ---

    public function createLabel(): string
    {
        return 'グループを作る';
    }

    public function fields(): array
    {
        return [
            new AdminField('name', FieldType::Text, 'グループの名前', help: '「卸」「法人」など、40 文字まで。グループは '.Groups::MAX_GROUPS.' 個まで作れます。', required: true, max: 40),
        ];
    }

    public function values(string $id): ?array
    {
        $group = Group::query()->find(strtolower($id));

        return $group === null ? null : ['name' => $group->name];
    }

    public function create(array $values, string $actor): string
    {
        return app(Groups::class)->create((string) ($values['name'] ?? ''), $actor)->id;
    }

    public function update(string $id, array $values, string $actor): void
    {
        $group = Group::query()->find(strtolower($id)) ?? throw new AdminRecordNotFound;
        app(Groups::class)->rename($group->id, (string) ($values['name'] ?? ''), $actor);
    }

    // --- 会員を探す（AdminLookupHandler） ---

    public function lookupLabel(): string
    {
        return '会員を探す';
    }

    public function lookupHint(): string
    {
        return 'メールアドレス・お客さんの ID（26 文字）・一覧に出る会員の ID（末尾 8 文字）のどれかを入れると、その会員の画面を開きます。そこでグループに追加できます。';
    }

    public function lookupScan(): bool
    {
        return false;
    }

    public function lookup(string $input, string $actor): string
    {
        $account = self::find($input);

        if ($account === null || (! self::eligible($account) && ! GroupMember::query()->whereKey($account->id)->exists())) {
            throw new AdminActionRefused('その会員は見つかりませんでした。グループに追加できるのは、会員登録したお客さんだけです。');
        }

        return $account->id;
    }

    // --- 卸価格の CSV（AdminExportHandler・AdminImportHandler） ---

    public function exportLabel(): string
    {
        return '卸価格の CSV を書き出す';
    }

    public function exportFields(): array
    {
        $parts = PriceCsv::parts();
        $options = [];

        for ($part = 1; $part <= min($parts, FieldType::OPTIONS_MAX); $part++) {
            $options['p'.$part] = $parts === 1 ? 'すべて' : number_format(($part - 1) * PriceCsv::MAX_ROWS + 1).'〜'.number_format($part * PriceCsv::MAX_ROWS).' 件目';
        }

        return [
            new AdminField('target', FieldType::Choice, '書き出す商品', help: '商品の種類ごとに 1 行で、グループごとの卸価格の列が付きます。空の欄は卸価格なし（定価）です。', required: true, options: PriceCsv::TARGETS, default: 'active'),
            new AdminField('part', FieldType::Choice, '書き出す範囲', help: '1 つのファイルは '.number_format(PriceCsv::MAX_ROWS).' 行までです。種類が多いお店は分けて書き出します。', required: true, options: $options, default: 'p1'),
        ];
    }

    public function export(array $values, string $actor): AdminCsv
    {
        $part = is_string($values['part'] ?? null) && preg_match('/\Ap([1-9][0-9]{0,2})\z/', $values['part'], $m) === 1 ? (int) $m[1] : 1;

        return PriceCsv::export((string) ($values['target'] ?? ''), max(1, $part));
    }

    public function importLabel(): string
    {
        return '卸価格の CSV を取り込む';
    }

    public function importFields(): array
    {
        return [
            new AdminField('blank', FieldType::Choice, '空の欄の扱い', help: '書き出した CSV を直して取り込む時は「卸価格なし」に、変える所だけを書いた CSV の時は「今のまま」にします。取り込んだだけでは変わりません（中身を確認して反映します）。', required: true, options: PriceImports::BLANKS, default: 'clear'),
        ];
    }

    public function import(string $content, array $values, string $actor): string
    {
        return app(PriceImports::class)->create($content, (string) ($values['blank'] ?? ''), $actor);
    }

    // --- 1 件の画面 ---

    private static function groupRecord(Group $group): AdminRecord
    {
        $counts = self::counts();
        $members = $counts['members'][$group->id] ?? 0;
        $listings = $counts['listings'][$group->id] ?? 0;
        $prices = $counts['prices'][$group->id] ?? 0;
        $only = Listing::query()->whereIn('id', GroupListing::query()->where('group_id', $group->id)->select('listing_id'))->orderBy('title')->orderBy('id')->limit(self::TABLE_ROWS)->get(['id', 'title']);
        $deletable = $members === 0 && $listings === 0;

        $facts = [
            new AdminFact('名前', CellType::Text, $group->name),
            new AdminFact('会員の数', CellType::Number, $members),
            new AdminFact('このグループだけに表示する商品', CellType::Number, $listings),
            new AdminFact('卸価格を入れた種類', CellType::Number, $prices),
            new AdminFact('作った日時', CellType::DateTime, $group->created_at),
        ];

        if (! $deletable) {
            $facts[] = new AdminFact('削除するには', CellType::Text, '会員と、このグループだけに表示する商品を外すと、削除できます。');
        }

        $tables = $only->isEmpty() ? [] : [new AdminTable('このグループだけに表示する商品（'.self::TABLE_ROWS.' 点まで）', [
            new AdminColumn('listing', '商品', CellType::Link),
        ], $only->map(static fn (Listing $l): AdminRow => new AdminRow(null, ['listing' => ['label' => mb_substr($l->title, 0, 200), 'kind' => 'listing', 'id' => $l->id]]))->values()->all())];

        $actions = $deletable ? [new AdminAction('delete', 'グループを削除する', "グループ「{$group->name}」を削除します。このグループの卸価格（{$prices} 件）も一緒に削除され、元に戻せません。", danger: true, money: true)] : [];

        return new AdminRecord("グループ「{$group->name}」", $facts, $tables, $actions);
    }

    private static function memberRecord(CustomerAccount $account): AdminRecord
    {
        $row = GroupMember::query()->find($account->id);
        $groups = self::groups();
        $byId = [];

        foreach ($groups as $group) {
            $byId[$group->id] = $group;
        }

        $current = $row === null ? null : ($byId[$row->group_id] ?? null);
        $eligible = self::eligible($account);
        $history = DomainEvent::query()->where('aggregate_type', 'customer_account')->where('aggregate_id', $account->id)
            ->whereIn('type', ['member_group.member_joined', 'member_group.member_left'])->orderByDesc('sequence')->limit(20)->get();
        $name = static fn (mixed $mark): string => ! is_string($mark) ? 'グループなし' : (isset($byId[$mark]) ? $byId[$mark]->name : '削除したグループ');

        $actions = [];
        $others = array_values(array_filter($groups, static fn (Group $g): bool => $g->id !== $current?->id));

        if ($eligible && $others !== []) {
            $options = [];

            foreach ($others as $group) {
                $options[$group->mark()] = mb_substr($group->name, 0, 40);
            }

            $actions[] = new AdminAction('join', $current === null ? 'グループに追加する' : 'ほかのグループへ移す',
                '選んだグループの卸価格で販売します（カートの値段も変わります。確認の画面の後のご注文は、もう一度確認してもらいます）。', fields: [
                    new AdminField('group', FieldType::Choice, 'グループ', required: true, options: $options, default: $others[0]->mark()),
                ], money: true);
        }

        if ($row !== null) {
            $actions[] = new AdminAction('leave', 'グループから解除する', 'グループの卸価格が効かなくなり、定価で販売します。このグループだけに表示する商品も見えなくなります。', money: true);
        }

        return new AdminRecord(self::memberName($account->id).' のグループ', [
            new AdminFact('会員', CellType::Link, self::customerLink($account->id)),
            new AdminFact('状態', CellType::Status, self::memberStatus($eligible)),
            new AdminFact('グループ', CellType::Text, $current === null ? 'グループなし' : $current->name),
            new AdminFact('グループに入った日時', CellType::DateTime, $row?->updated_at),
        ], [
            new AdminTable('グループの変更の履歴（新しい順に 20 件まで）', [
                new AdminColumn('at', '日時', CellType::DateTime),
                new AdminColumn('change', '変更', CellType::Text),
            ], $history->map(static fn (DomainEvent $e): AdminRow => new AdminRow(null, [
                'at' => $e->occurred_at,
                'change' => $e->type === 'member_group.member_left' ? $name($e->payload['group'] ?? null).' → グループなし' : $name($e->payload['from'] ?? null).' → '.$name($e->payload['group'] ?? null),
            ]))->values()->all()),
        ], $actions);
    }

    private static function importRecord(PriceImport $import): AdminRecord
    {
        $pending = $import->status === 'pending';
        $same = PriceImport::query()->where('file_hash', $import->file_hash)->whereKeyNot($import->id)->where('created_at', '<=', $import->created_at)->orderByDesc('created_at')->first();
        $facts = [
            new AdminFact('状態', CellType::Status, self::importStatus($import)),
            new AdminFact('空の欄の扱い', CellType::Text, PriceImports::BLANKS[$import->blank] ?? $import->blank),
            new AdminFact('CSV の行', CellType::Number, $import->rows_count),
            new AdminFact($import->status === 'applied' ? '反映した卸価格' : '反映する卸価格', CellType::Number, $import->status === 'applied' ? $import->applied_count : $import->ready_count),
            new AdminFact('変わらない行', CellType::Number, $import->unchanged_count),
            new AdminFact('反映しない行', CellType::Number, $import->skipped_count),
            new AdminFact('同じファイル', CellType::Text, $same === null ? null : self::time($same->created_at).' に取り込んだファイルと同じです'),
            new AdminFact('取り込んだ日時', CellType::DateTime, $import->created_at),
            new AdminFact($import->status === 'discarded' ? '取りやめた日時' : '反映した日時', CellType::DateTime, $import->decided_at),
        ];

        $actions = [];

        if ($pending && $import->ready_count > 0) {
            $actions[] = new AdminAction('apply', "{$import->ready_count} 件の卸価格を反映する",
                "{$import->ready_count} 件の卸価格を変えます。グループの会員のカートの値段も変わります（確認の画面の後のご注文は、もう一度確認してもらいます）。取り込んだ後に変わった卸価格は変えません。", money: true);
        }

        if ($pending) {
            $actions[] = new AdminAction('discard', '取りやめる', 'この取り込みを取りやめます（商品の設定はそのままです）。');
        }

        return new AdminRecord('卸価格の取り込み '.self::time($import->created_at), $facts, self::importTables($import), $actions);
    }

    /**
     * 反映する（した）卸価格の表と、反映しない行の表（どちらも先頭の 200 行）
     *
     * @return list<AdminTable>
     */
    private static function importTables(PriceImport $import): array
    {
        $go = $import->lines()->whereIn('status', ['ready', 'applied'])->orderBy('line')->orderBy('id')->limit(self::TABLE_ROWS)->get();
        $skipped = $import->lines()->where('status', 'skipped')->orderBy('line')->orderBy('id')->limit(self::TABLE_ROWS)->get();
        $all = $go->concat($skipped);
        $listings = Listing::query()->whereIn('id', $all->pluck('listing_id')->filter()->unique()->values()->all())->pluck('title', 'id');
        $labels = VariantRows::labels(ListingVariant::query()->whereIn('id', $all->pluck('variant_id')->filter()->unique()->values()->all())->get()->all());
        $groups = Group::query()->pluck('name', 'id');
        $link = static fn (PriceImportLine $l): ?array => $l->listing_id === null || ! isset($listings[$l->listing_id]) ? null
            : ['label' => mb_substr((string) $listings[$l->listing_id], 0, 200), 'kind' => 'listing', 'id' => $l->listing_id];
        $tables = [];

        if ($go->isNotEmpty()) {
            $tables[] = new AdminTable(($import->status === 'applied' ? '反映した卸価格' : '反映する卸価格').'（先頭の '.self::TABLE_ROWS.' 件まで）', [
                new AdminColumn('line', '行', CellType::Number),
                new AdminColumn('listing', '商品', CellType::Link),
                new AdminColumn('variant', '種類', CellType::Text),
                new AdminColumn('group', 'グループ', CellType::Text),
                new AdminColumn('before', '今の卸価格', CellType::Text),
                new AdminColumn('after', '反映後', CellType::Text),
            ], $go->map(static fn (PriceImportLine $l): AdminRow => new AdminRow(null, [
                'line' => $l->line,
                'listing' => $link($l),
                'variant' => $l->variant_id === null ? null : (($labels[$l->variant_id] ?? '') === '' ? null : mb_substr($labels[$l->variant_id], 0, 200)),
                'group' => $l->group_id === null ? '削除したグループ' : mb_substr((string) ($groups[$l->group_id] ?? ''), 0, 200),
                'before' => self::amount($l->amount_before),
                'after' => self::amount($l->amount),
            ]))->values()->all());
        }

        if ($skipped->isNotEmpty()) {
            $tables[] = new AdminTable('反映しない行（先頭の '.self::TABLE_ROWS.' 件まで）', [
                new AdminColumn('line', '行', CellType::Number),
                new AdminColumn('listing', '商品', CellType::Link),
                new AdminColumn('reason', '理由', CellType::Text),
            ], $skipped->map(static fn (PriceImportLine $l): AdminRow => new AdminRow(null, [
                'line' => $l->line,
                'listing' => $link($l),
                'reason' => PriceImports::REASONS[(string) $l->reason] ?? null,
            ]))->values()->all());
        }

        return $tables;
    }

    // --- 補助 ---

    /**
     * Groups の誤り（ValidationException）を、店の人に見せる断りにする
     */
    private static function refusing(\Closure $work): void
    {
        try {
            $work();
        } catch (ValidationException $e) {
            throw new AdminActionRefused((string) collect($e->errors())->flatten()->first());
        }
    }

    /**
     * 入れた文から会員の台帳（メール・お客さんの ID・会員の ID の末尾 8 文字）
     */
    private static function find(string $input): ?CustomerAccount
    {
        $input = trim($input);

        if (str_contains($input, '@')) {
            return app(CustomerAccounts::class)->findByEmail($input);
        }

        $id = strtolower((string) preg_replace('/[\s\x{3000}]+|\A会員/u', '', mb_convert_kana($input, 'as')));

        if (preg_match('/\A[0-9a-hjkmnp-tv-z]{26}\z/', $id) === 1) {
            return CustomerAccount::query()->find($id);
        }

        if (preg_match('/\A[0-9a-hjkmnp-tv-z]{8}\z/', $id) !== 1) {
            return null;
        }

        // 末尾 8 文字が同じ台帳が 2 つあれば決められない（ほぼ起きない。お客さんの ID で入れてもらう）
        $found = CustomerAccount::query()->where('id', 'like', '%'.$id)->limit(2)->get();

        return $found->count() === 1 ? $found->first() : null;
    }

    private static function eligible(CustomerAccount $account): bool
    {
        return $account->member_since !== null && $account->disabled_at === null && $account->merged_into_id === null;
    }

    /**
     * @return list<Group>
     */
    private static function groups(): array
    {
        return app(Groups::class)->all();
    }

    /**
     * グループごとの会員・グループだけの商品・卸価格を入れた種類の数
     *
     * @return array{members: array<string, int>, listings: array<string, int>, prices: array<string, int>}
     */
    private static function counts(): array
    {
        $of = static fn (string $table): array => DB::table($table)->selectRaw('group_id, count(*) AS n')->groupBy('group_id')->pluck('n', 'group_id')
            ->map(static fn (mixed $n): int => (int) $n)->all();

        return ['members' => $of('member_groups_members'), 'listings' => $of('member_groups_listings'), 'prices' => $of('member_groups_prices')];
    }

    /**
     * @param  array{members: array<string, int>, listings: array<string, int>, prices: array<string, int>}  $counts
     */
    private static function summary(Group $group, array $counts): string
    {
        return '会員 '.($counts['members'][$group->id] ?? 0).' 人・このグループだけの商品 '.($counts['listings'][$group->id] ?? 0).' 点・卸価格 '.($counts['prices'][$group->id] ?? 0).' 件';
    }

    private static function memberName(string $accountId): string
    {
        return ApplicationAdmin::memberName($accountId);
    }

    /**
     * 核の「お客さん」の画面へ（名前やメールはそこで、記録を残して見る）
     *
     * @return array{label: string, kind: string, id: string}
     */
    private static function customerLink(string $accountId): array
    {
        return ApplicationAdmin::customerLink($accountId);
    }

    /**
     * @return array{label: string, tone: string}
     */
    private static function memberStatus(bool $eligible): array
    {
        return $eligible ? ['label' => '会員', 'tone' => 'good'] : ['label' => '会員でなくなった（卸価格は効きません）', 'tone' => 'muted'];
    }

    /**
     * @return array{label: string, tone: string}
     */
    private static function importStatus(PriceImport $import): array
    {
        return match ($import->status) {
            'pending' => ['label' => '確認待ち', 'tone' => 'warn'],
            'applied' => ['label' => '反映した', 'tone' => 'good'],
            default => ['label' => '取りやめた', 'tone' => 'muted'],
        };
    }

    private static function amount(?int $amount): string
    {
        return $amount === null ? '卸価格なし' : Money::format($amount);
    }

    private static function time(?CarbonImmutable $at): string
    {
        return $at === null ? '' : $at->setTimezone(self::ZONE)->format('Y/m/d H:i');
    }
}
