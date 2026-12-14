<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 運営のログイン中のセッションの終わり方に「決めた接続元の外から使われた」（source）を足す（ADR 0119）。
 * 管理画面の入口を開いた形で、運営のアカウントのセッションを接続元の外へ持ち出した時に、そのセッションを終える
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE operator_sessions DROP CONSTRAINT operator_sessions_end');
        DB::statement("ALTER TABLE operator_sessions ADD CONSTRAINT operator_sessions_end CHECK (
            (ended_at IS NULL AND end_reason IS NULL)
            OR (ended_at IS NOT NULL AND end_reason IN ('logout', 'ended_by_self', 'others', 'passkey_removed', 'disabled', 'expired', 'source'))
        )");
    }

    public function down(): void
    {
        // 足した終わり方の行は、前の決まりで言える「期限」に寄せてから戻す
        DB::statement("UPDATE operator_sessions SET end_reason = 'expired' WHERE end_reason = 'source'");
        DB::statement('ALTER TABLE operator_sessions DROP CONSTRAINT operator_sessions_end');
        DB::statement("ALTER TABLE operator_sessions ADD CONSTRAINT operator_sessions_end CHECK (
            (ended_at IS NULL AND end_reason IS NULL)
            OR (ended_at IS NOT NULL AND end_reason IN ('logout', 'ended_by_self', 'others', 'passkey_removed', 'disabled', 'expired'))
        )");
    }
};
