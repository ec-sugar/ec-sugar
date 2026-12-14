<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 運営の立ち入り（ADR 0116 の 4・ADR 0046 の 3）。店の人のいる店に運営が入った日を、運営 × 店 × 日に 1 行。
 * 1 行目を書けた時だけ店のオーナーに知らせる（同じ人の同じ店への立ち入りは 1 日 1 回にまとめる）。中身（何を見たか）は監査ログにある
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operator_shop_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('operator_id')->constrained('operators')->cascadeOnDelete();
            $table->string('tenant_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->date('entered_on');                         // 表示の時間帯（日本）の日付
            $table->timestampTz('first_at');
            $table->unique(['operator_id', 'tenant_id', 'entered_on']);
            $table->index(['tenant_id', 'first_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_shop_entries');
    }
};
