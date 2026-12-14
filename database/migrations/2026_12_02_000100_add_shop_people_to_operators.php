<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 店の人（ADR 0116）。運営と同じ表に種類（operator 運営・shop 店の人）を足し、店ごとの権限の行に「店のオーナー」の印を足す。
 * いた行はすべて運営で、店のオーナーの印は無い（今までと同じ）。
 *
 * DB でも守る: 店の人は運営のオーナーにならない（全部の店に届く役割を、画面やコマンドの抜けで持たせない）。
 * 店のオーナーの印はお金の段階の行だけ（店のオーナーはお金の段階を含む）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operators', function (Blueprint $table): void {
            $table->string('kind', 16)->default('operator');
        });
        DB::statement("ALTER TABLE operators ADD CONSTRAINT operators_kind CHECK (kind IN ('operator', 'shop'))");
        DB::statement("ALTER TABLE operators ADD CONSTRAINT operators_shop_people_are_staff CHECK (kind = 'operator' OR role = 'staff')");

        Schema::table('operator_grants', function (Blueprint $table): void {
            $table->boolean('owner')->default(false);
        });
        DB::statement("ALTER TABLE operator_grants ADD CONSTRAINT operator_grants_owner_has_money CHECK (NOT owner OR level = 'money')");
    }

    public function down(): void
    {
        Schema::table('operator_grants', function (Blueprint $table): void {
            $table->dropColumn('owner');
        });
        Schema::table('operators', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
    }
};
