<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 会員グループ（App「会員グループ」、ADR 0114）。プラグインの表なので名前は member_groups で始め、核の表は変えない（外部キーだけ）。
 *
 * - member_groups_groups: 店が作るグループ（「卸」「法人」など。8 個まで。App の画面の絞り込みの上限から）
 * - member_groups_members: 会員の台帳ごとの入っているグループ（会員は 1 つのグループにだけ入る）
 * - member_groups_prices: 種類 × グループの卸価格（税込みの円。単価そのものになる）
 * - member_groups_listings: そのグループの会員だけに見せる商品
 *
 * 名前・メールは持たない（会員は台帳の ID だけ）。グループと卸価格はお金に効くので、書き込みは連鎖のロック → 行の錠 → 同じトランザクションでイベント
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_groups_groups', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name', 40);
            $table->smallInteger('position');
            $table->timestampsTz();
            $table->unique('name');
        });
        DB::statement('ALTER TABLE member_groups_groups ADD CONSTRAINT member_groups_groups_name_check CHECK (char_length(btrim(name)) BETWEEN 1 AND 40)');

        Schema::create('member_groups_members', function (Blueprint $table): void {
            $table->foreignUlid('customer_account_id')->primary()->constrained('customer_accounts')->restrictOnDelete();
            $table->foreignUlid('group_id')->constrained('member_groups_groups')->restrictOnDelete();
            $table->timestampsTz();
            $table->index('group_id');
        });

        Schema::create('member_groups_prices', function (Blueprint $table): void {
            $table->foreignUlid('variant_id')->constrained('listing_variants')->cascadeOnDelete();
            $table->foreignUlid('group_id')->constrained('member_groups_groups')->cascadeOnDelete();
            $table->foreignUlid('listing_id')->constrained('listings')->cascadeOnDelete();
            $table->bigInteger('amount');
            $table->timestampsTz();
            $table->primary(['variant_id', 'group_id']);
            $table->index(['group_id', 'listing_id']);
        });
        // 卸価格は 1 円から 99,999,999 円まで（定価の入力と同じ上限。0 円の卸価格は作らない）
        DB::statement('ALTER TABLE member_groups_prices ADD CONSTRAINT member_groups_prices_amount_check CHECK (amount BETWEEN 1 AND 99999999)');

        Schema::create('member_groups_listings', function (Blueprint $table): void {
            $table->foreignUlid('listing_id')->primary()->constrained('listings')->cascadeOnDelete();
            $table->foreignUlid('group_id')->constrained('member_groups_groups')->restrictOnDelete();
            $table->timestampsTz();
            $table->index('group_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_groups_listings');
        Schema::dropIfExists('member_groups_prices');
        Schema::dropIfExists('member_groups_members');
        Schema::dropIfExists('member_groups_groups');
    }
};
