<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups;

use App\Core\Plugin\AdminPage\AdminAction;
use App\Core\Plugin\AdminPage\AdminColumn;
use App\Core\Plugin\AdminPage\AdminFact;
use App\Core\Plugin\AdminPage\AdminField;
use App\Core\Plugin\AdminPage\AdminRecord;
use App\Core\Plugin\AdminPage\AdminRow;
use App\Core\Plugin\AdminPage\AdminRows;
use App\Core\Plugin\AdminPage\AdminTable;
use App\Core\Plugin\AdminPage\CellType;
use App\Core\Plugin\AdminPage\FieldType;
use EcSugar\PluginMemberGroups\Models\Group;
use EcSugar\PluginMemberGroups\Models\GroupApplication;

/**
 * 管理画面の「会員グループ」の、法人・卸のお申し込みの一覧（絞り込み「審査待ち」）と 1 件の画面（ADR 0114 の 5）。GroupAdminPage から呼ぶ。
 *
 * - 一覧には会社名などを出さない（会員の ID の末尾 8 文字・状態・日時だけ）。会社名・部署・電話・ご利用の目的は 1 件の画面だけで、
 *   お客さんが店に宛てて書いたものなので個人情報の印（personal。核が運用の段階の人にだけ出し、見たことを監査ログに残す）
 * - 操作は「承認してグループに入れる」（グループを選ぶ欄。単価が変わるので money）と「お断りする」（取り消せないので danger）。審査待ちの間だけ
 */
final class ApplicationAdmin
{
    /** 表の行の上限（核の上限） */
    private const int TABLE_ROWS = 200;

    private const array STATUSES = [
        GroupApplication::PENDING => ['label' => '審査待ち', 'tone' => 'warn'],
        GroupApplication::APPROVED => ['label' => '承認した', 'tone' => 'good'],
        GroupApplication::DECLINED => ['label' => 'お断りした', 'tone' => 'muted'],
    ];

    /**
     * 審査待ちのお申し込み（古い順。先に届いたものから見る）
     */
    public static function rows(int $page, int $perPage): AdminRows
    {
        $query = GroupApplication::query()->where('status', GroupApplication::PENDING);
        $total = (clone $query)->count();
        // 一覧では暗号化した欄を読まない（会社名などを出さないため、列を選んで取る）
        $rows = $query->orderBy('created_at')->orderBy('id')->forPage($page, $perPage)->get(['id', 'customer_account_id', 'status', 'created_at']);

        return new AdminRows($rows->map(static fn (GroupApplication $a): AdminRow => new AdminRow($a->id, [
            'name' => 'お申し込み '.self::memberName($a->customer_account_id),
            'customer' => self::customerLink($a->customer_account_id),
            'state' => self::STATUSES[$a->status] ?? self::STATUSES[GroupApplication::PENDING],
            'at' => $a->created_at,
        ]))->values()->all(), $total);
    }

    /**
     * @param  list<Group>  $groups  並びの順
     */
    public static function record(GroupApplication $application, array $groups): AdminRecord
    {
        $pending = $application->status === GroupApplication::PENDING;
        $group = $application->group_id === null ? null : collect($groups)->first(static fn (Group $g): bool => $g->id === $application->group_id);

        $facts = [
            new AdminFact('状態', CellType::Status, self::STATUSES[$application->status] ?? self::STATUSES[GroupApplication::PENDING]),
            new AdminFact('会員', CellType::Link, self::customerLink($application->customer_account_id)),
            new AdminFact('会社名・屋号', CellType::Text, self::cut($application->company), personal: true),
            new AdminFact('部署', CellType::Text, $application->department === null ? null : self::cut($application->department), personal: true),
            new AdminFact('電話番号', CellType::Text, $application->phone, personal: true),
            new AdminFact('お申し込みの日時', CellType::DateTime, $application->created_at),
        ];

        if ($application->status === GroupApplication::APPROVED) {
            $facts[] = new AdminFact('入れたグループ', CellType::Text, $group === null ? '削除したグループ' : $group->name);
        }

        if (! $pending) {
            $facts[] = new AdminFact($application->status === GroupApplication::APPROVED ? '承認した日時' : 'お断りした日時', CellType::DateTime, $application->decided_at);
        }

        $actions = [];

        if ($pending && $groups !== []) {
            $options = [];

            foreach ($groups as $g) {
                $options[$g->mark()] = mb_substr($g->name, 0, 40);
            }

            $actions[] = new AdminAction('approve', '承認してグループに入れる',
                '選んだグループに入れ、そのグループの卸価格で販売します。お客さんに、承認したことをメールでお知らせします（グループの名前は載せません）。', fields: [
                    new AdminField('group', FieldType::Choice, '入れるグループ', required: true, options: $options, default: $groups[0]->mark()),
                ], money: true);
        }

        if ($pending && $groups === []) {
            $facts[] = new AdminFact('承認するには', CellType::Text, '先に絞り込みの「グループ」で、入れるグループを作ってください。');
        }

        if ($pending) {
            $actions[] = new AdminAction('decline', 'お断りする',
                'このお申し込みをお断りします。お客さんに、今回はお受けできなかったことをメールでお知らせします。取り消せません（お客さんはもう一度お申し込みできます）。', danger: true);
        }

        // ご利用の目的（500 文字まで）は 1 つの値の上限（200 文字）を越えるので、表の行に分けて出す（お問い合わせの本文と同じ形）
        $tables = $application->purpose === null ? [] : [new AdminTable('ご利用の目的', [new AdminColumn('text', '内容', CellType::Text)], array_map(
            static fn (string $part): AdminRow => new AdminRow(null, ['text' => $part]),
            self::lines($application->purpose),
        ), personal: true)];

        return new AdminRecord('法人・卸のお申し込み（'.self::memberName($application->customer_account_id).'）', $facts, $tables, $actions);
    }

    public static function memberName(string $accountId): string
    {
        return '会員 '.strtoupper(substr($accountId, -8));
    }

    /**
     * 核の「お客さん」の画面へ（名前やメールはそこで、記録を残して見る）
     *
     * @return array{label: string, kind: string, id: string}
     */
    public static function customerLink(string $accountId): array
    {
        return ['label' => self::memberName($accountId), 'kind' => 'customer', 'id' => $accountId];
    }

    /**
     * 文を表の行に分ける（改行ごとの行、長い行は 200 文字ずつ。空の行は出さない）。行が多すぎるときは、改行を空白にして 200 文字ずつに
     *
     * @return list<string>
     */
    private static function lines(string $text): array
    {
        $rows = [];

        foreach (explode("\n", $text) as $line) {
            if (trim($line) !== '') {
                array_push($rows, ...mb_str_split($line, CellType::TEXT_MAX));
            }
        }

        return count($rows) <= self::TABLE_ROWS ? $rows : mb_str_split(str_replace("\n", ' ', $text), CellType::TEXT_MAX);
    }

    private static function cut(string $text): string
    {
        return mb_strlen($text) > CellType::TEXT_MAX ? mb_substr($text, 0, CellType::TEXT_MAX - 1).'…' : $text;
    }
}
