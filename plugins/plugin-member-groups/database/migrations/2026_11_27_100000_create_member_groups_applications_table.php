<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 法人・卸のお申し込み（App「会員グループ」、ADR 0114 の 5）。会員がマイページから送り、店が承認してグループに入れるか、お断りする。
 *
 * - 会社名（屋号）・部署・電話・ご利用の目的は店の鍵で暗号化した text（ADR 0010）。探さないのでブラインドインデックスは持たない
 * - 状態は pending（審査待ち）→ approved（承認した。入れたグループ）か declined（お断りした）。1 人の審査待ちは 1 件だけ（部分の一意の索引）
 * - mailed_at は結果のメールを送った印（同じ結果のメールを 2 通送らないフラグ。状態ではない）
 * - 退会した会員の行は消す（CustomerLeft）。グループを消したら入れたグループは空にする（承認の記録は残す）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_groups_applications', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_account_id')->constrained('customer_accounts')->restrictOnDelete();
            $table->text('company');
            $table->text('department')->nullable();
            $table->text('phone')->nullable();
            $table->text('purpose')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignUlid('group_id')->nullable()->constrained('member_groups_groups')->nullOnDelete();
            $table->string('decided_by', 64)->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('mailed_at')->nullable();
            $table->timestampsTz();

            $table->index(['status', 'created_at']);
            $table->index(['customer_account_id', 'created_at']);
        });

        DB::statement("ALTER TABLE member_groups_applications ADD CONSTRAINT member_groups_applications_status_check CHECK (status IN ('pending', 'approved', 'declined'))");
        DB::statement("ALTER TABLE member_groups_applications ADD CONSTRAINT member_groups_applications_decided_check CHECK ((status = 'pending') = (decided_at IS NULL))");
        // 結果のメールは審査が済んだ後だけ
        DB::statement("ALTER TABLE member_groups_applications ADD CONSTRAINT member_groups_applications_mailed_check CHECK (mailed_at IS NULL OR status <> 'pending')");
        // 1 人が同時に持てる審査待ちは 1 件（アプリの確かめをすり抜けても DB が断る）
        DB::statement("CREATE UNIQUE INDEX member_groups_applications_one_pending ON member_groups_applications (customer_account_id) WHERE status = 'pending'");
    }

    public function down(): void
    {
        Schema::dropIfExists('member_groups_applications');
    }
};
