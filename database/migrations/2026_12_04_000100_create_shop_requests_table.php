<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 店を作る依頼（SaaS の区切り 3、ADR 0117）。Web は依頼の行を置くだけで、店とその DB を作るのは queue の仕事（ProvisionShop）。
 * 消さずに残す（誰がいつ何を頼み、どうなったか）。最初の店のオーナーのアドレスは運営と同じく暗号文と HMAC（ADR 0112）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('tenant_id', 32);                    // 作る店の ID（まだ tenants には無い）
            $table->string('domain', 253);
            $table->string('name', 100);
            $table->text('owner_email');                        // 暗号文（OperatorEmail の cast）
            $table->char('owner_email_index', 64);
            $table->string('status', 16)->default('queued');    // queued | creating | created | failed
            $table->string('failure', 200)->nullable();         // 断った・落ちた理由（見せてよい文だけ）
            $table->foreignUlid('requested_by')->nullable()->constrained('operators')->nullOnDelete();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            $table->index('created_at');
        });

        DB::statement("ALTER TABLE shop_requests ADD CONSTRAINT shop_requests_status CHECK (status IN ('queued', 'creating', 'created', 'failed'))");
        DB::statement("ALTER TABLE shop_requests ADD CONSTRAINT shop_requests_owner_email_sealed CHECK (position('@' in owner_email) = 0)");
        DB::statement("ALTER TABLE shop_requests ADD CONSTRAINT shop_requests_owner_email_index_format CHECK (owner_email_index ~ '^[0-9a-f]{64}$')");
        // 同じ店の ID・ホストを、待っている・作っている依頼で二重に持たない（2 つ同時に頼んでも 1 つ）
        DB::statement("CREATE UNIQUE INDEX shop_requests_open_tenant ON shop_requests (tenant_id) WHERE status IN ('queued', 'creating')");
        DB::statement("CREATE UNIQUE INDEX shop_requests_open_domain ON shop_requests (domain) WHERE status IN ('queued', 'creating')");
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_requests');
    }
};
