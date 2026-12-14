<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 店を作る依頼に、数える時だけの正規化をしたメールアドレスの HMAC を足す（ADR 0118）。
 *
 * 「1 つのメールアドレスで 1 店」を、+ より後ろや Gmail のドットを変えただけのアドレスで越えさせないため。
 * 保存するアドレス（暗号文）と検索用の HMAC（owner_email_index）は変えない。前からある依頼は null のまま（運営が置いたもので、数えない）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_requests', function (Blueprint $table): void {
            $table->char('owner_count_index', 64)->nullable();
            $table->index(['source', 'owner_count_index']);
        });

        DB::statement("ALTER TABLE shop_requests ADD CONSTRAINT shop_requests_owner_count_index_format CHECK (owner_count_index IS NULL OR owner_count_index ~ '^[0-9a-f]{64}$')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE shop_requests DROP CONSTRAINT IF EXISTS shop_requests_owner_count_index_format');
        Schema::table('shop_requests', function (Blueprint $table): void {
            $table->dropIndex(['source', 'owner_count_index']);
            $table->dropColumn('owner_count_index');
        });
    }
};
