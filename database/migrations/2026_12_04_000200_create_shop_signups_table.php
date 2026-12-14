<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 店の申し込み（SaaS の区切り 4、ADR 0118）。メールのコードを確かめた人だけが、店を作る依頼（shop_requests。ADR 0117）を 1 つ置ける。
 *
 * - アドレスは運営と同じく暗号文と HMAC（ADR 0112）。コードは行の ID と合わせた HMAC、ブラウザの印は SHA-256 だけを残す
 * - 店を作る依頼に、どこから来たか（source: admin = 管理画面の運営のオーナー・signup = 申し込み）を足す。
 *   1 日の数の上限を入口ごとに数え、「1 つのメールで 1 店」を申し込みの依頼だけで見るため
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_requests', function (Blueprint $table): void {
            $table->string('source', 16)->default('admin');
            $table->index(['source', 'owner_email_index']);
        });

        DB::statement("ALTER TABLE shop_requests ADD CONSTRAINT shop_requests_source CHECK (source IN ('admin', 'signup'))");

        Schema::create('shop_signups', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->text('email');                              // 暗号文（OperatorEmail の cast）
            $table->char('email_index', 64);
            $table->char('code_hash', 64);                      // 行の ID とコードの HMAC
            $table->char('browser_hash', 64);                   // 始めたブラウザに渡した印の SHA-256
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('expires_at');                  // コードの期限。確かめた後は、店の名前を決めるまでの期限
            $table->timestampTz('verified_at')->nullable();
            $table->timestampTz('terms_accepted_at')->nullable();
            $table->string('terms_url', 300)->nullable();       // 同意した時に示していた規約の URL
            $table->foreignUlid('shop_request_id')->nullable()->constrained('shop_requests')->nullOnDelete();
            $table->timestampsTz();

            $table->index('email_index');
            $table->index('created_at');
        });

        DB::statement("ALTER TABLE shop_signups ADD CONSTRAINT shop_signups_email_sealed CHECK (position('@' in email) = 0)");
        DB::statement("ALTER TABLE shop_signups ADD CONSTRAINT shop_signups_email_index_format CHECK (email_index ~ '^[0-9a-f]{64}$')");
        DB::statement("ALTER TABLE shop_signups ADD CONSTRAINT shop_signups_hashes_format CHECK (code_hash ~ '^[0-9a-f]{64}$' AND browser_hash ~ '^[0-9a-f]{64}$')");
        // メールを確かめていない申し込みに、店を作る依頼を結び付けない
        DB::statement('ALTER TABLE shop_signups ADD CONSTRAINT shop_signups_request_after_verify CHECK (shop_request_id IS NULL OR verified_at IS NOT NULL)');
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_signups');
        DB::statement('ALTER TABLE shop_requests DROP CONSTRAINT IF EXISTS shop_requests_source');
        Schema::table('shop_requests', function (Blueprint $table): void {
            $table->dropIndex(['source', 'owner_email_index']);
            $table->dropColumn('source');
        });
    }
};
