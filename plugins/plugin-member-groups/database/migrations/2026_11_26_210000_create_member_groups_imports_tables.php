<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 会員グループの卸価格の CSV の取り込み（App「会員グループ」、ADR 0114・0051）。プラグインの表なので名前は member_groups で始め、核の表は変えない（参照するだけ）。
 *
 * - member_groups_imports: 取り込んだ CSV 1 つ（確認待ち → 反映した・取りやめた）。ファイルそのものは置かない（同じファイルかはハッシュで見る）
 * - member_groups_import_lines: 反映する卸価格 1 つ（CSV の行 × グループ。今の額と新しい額）か、反映しない行 1 つ（理由）
 *
 * 個人情報は無い（商品・種類・グループの ID と額だけ）。反映は 1 件の画面で店の人が中身を見て押した時だけ（お金の段階）。
 * グループや種類が消えても取り込みの記録は残す（行の参照は空にし、反映の時に飛ばす）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_groups_imports', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('status', 16)->default('pending');
            // 空の欄の扱い（clear は「卸価格なし」にする、keep は今のまま）
            $table->string('blank', 8);
            $table->char('file_hash', 64);
            $table->unsignedInteger('rows_count');
            $table->unsignedInteger('ready_count');
            $table->unsignedInteger('unchanged_count');
            $table->unsignedInteger('skipped_count');
            $table->unsignedInteger('applied_count')->default(0);
            $table->string('created_by', 64);
            $table->string('decided_by', 64)->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();

            $table->index(['status', 'created_at']);
        });

        Schema::create('member_groups_import_lines', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('import_id')->constrained('member_groups_imports')->cascadeOnDelete();
            $table->unsignedInteger('line');
            $table->string('status', 16);
            $table->string('reason', 32)->nullable();
            $table->foreignUlid('listing_id')->nullable()->constrained('listings')->nullOnDelete();
            $table->foreignUlid('variant_id')->nullable()->constrained('listing_variants')->nullOnDelete();
            $table->foreignUlid('group_id')->nullable()->constrained('member_groups_groups')->nullOnDelete();
            // 取り込んだ時の卸価格と、反映する卸価格（どちらも null は「卸価格なし」）
            $table->bigInteger('amount_before')->nullable();
            $table->bigInteger('amount')->nullable();
            $table->timestampsTz();

            $table->index(['import_id', 'status', 'line']);
        });

        DB::statement("ALTER TABLE member_groups_imports ADD CONSTRAINT member_groups_imports_status_check CHECK (status IN ('pending', 'applied', 'discarded'))");
        DB::statement("ALTER TABLE member_groups_imports ADD CONSTRAINT member_groups_imports_blank_check CHECK (blank IN ('clear', 'keep'))");
        DB::statement("ALTER TABLE member_groups_imports ADD CONSTRAINT member_groups_imports_decided_check CHECK ((status = 'pending') = (decided_at IS NULL))");
        DB::statement('ALTER TABLE member_groups_imports ADD CONSTRAINT member_groups_imports_counts_check CHECK (applied_count <= ready_count)');
        DB::statement("ALTER TABLE member_groups_import_lines ADD CONSTRAINT member_groups_import_lines_status_check CHECK (status IN ('ready', 'skipped', 'applied'))");
        // 反映しない行は理由が必ずある。反映する・した行は理由が無い
        DB::statement("ALTER TABLE member_groups_import_lines ADD CONSTRAINT member_groups_import_lines_shape_check CHECK ((status = 'skipped') = (reason IS NOT NULL))");
        // 額は卸価格の決まり（1〜99,999,999 円。member_groups_prices と同じ）の中
        DB::statement('ALTER TABLE member_groups_import_lines ADD CONSTRAINT member_groups_import_lines_amount_check CHECK ((amount IS NULL OR amount BETWEEN 1 AND 99999999) AND (amount_before IS NULL OR amount_before BETWEEN 1 AND 99999999))');
    }

    public function down(): void
    {
        Schema::dropIfExists('member_groups_import_lines');
        Schema::dropIfExists('member_groups_imports');
    }
};
