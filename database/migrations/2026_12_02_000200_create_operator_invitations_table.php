<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 店の人の招待（ADR 0116）。店のオーナーがメールアドレスと権限を決めて送り、受けた人がパスキーを登録する（か、今のアカウントに権限を足す）。
 *
 * - メールアドレスは運営と同じく APP_KEY で暗号化し（ADR 0112）、照合は HMAC の `email_index`
 * - リンクの合い言葉は SHA-256 だけを持つ（平文は送るメールにだけ）。1 回だけ・期限つき
 * - 消さずに残す（受けた・取り消した・切れた）。誰がいつ招待したかの記録になる
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operator_invitations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->text('email');                              // 暗号文（OperatorEmail の cast）
            $table->char('email_index', 64);                    // 小文字にそろえたアドレスの HMAC（Operator::emailIndex）
            $table->string('level', 16);                        // read | operate | money | owner
            $table->char('token_hash', 64)->unique();
            $table->foreignUlid('invited_by')->nullable()->constrained('operators')->nullOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->foreignUlid('accepted_by')->nullable()->constrained('operators')->nullOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'email_index']);
            $table->index(['tenant_id', 'created_at']);
        });

        DB::statement("ALTER TABLE operator_invitations ADD CONSTRAINT operator_invitations_level CHECK (level IN ('read', 'operate', 'money', 'owner'))");
        // 平文のアドレスを書かせない（暗号文には @ が出ない。ADR 0112 の段階 2 と同じ守り）
        DB::statement("ALTER TABLE operator_invitations ADD CONSTRAINT operator_invitations_email_sealed CHECK (position('@' in email) = 0)");
        DB::statement("ALTER TABLE operator_invitations ADD CONSTRAINT operator_invitations_email_index_format CHECK (email_index ~ '^[0-9a-f]{64}$')");
        DB::statement('ALTER TABLE operator_invitations ADD CONSTRAINT operator_invitations_one_end CHECK (accepted_at IS NULL OR revoked_at IS NULL)');
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_invitations');
    }
};
