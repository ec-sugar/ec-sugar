<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * App「店への通知」の送った通知の記録に、ほかの App が宣言した通知の種類（ADR 0115。「member-groups.applied」のような App の名前.種類）も入れられるようにする。
 * 種類の列を 16 文字から 64 文字に広げ、決まった 4 つ（paid・cancelled・low_stock・test）か、App の種類の名前の形だけを受ける CHECK に替える。
 * 名前の形は核の ShopNoticeKind と同じ（App の名前は英小文字で始まる 2〜32 文字、種類は英小文字で始まる 1〜24 文字）
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE shop_notify_notices DROP CONSTRAINT shop_notify_notices_kind_known');
        DB::statement('ALTER TABLE shop_notify_notices ALTER COLUMN kind TYPE varchar(64)');
        DB::statement("ALTER TABLE shop_notify_notices ADD CONSTRAINT shop_notify_notices_kind_known CHECK (kind IN ('paid', 'cancelled', 'low_stock', 'test') OR kind ~ '^[a-z][a-z0-9-]{1,31}\\.[a-z][a-z0-9_]{0,23}$')");
    }

    public function down(): void
    {
        DB::statement('DELETE FROM shop_notify_notices WHERE kind NOT IN (\'paid\', \'cancelled\', \'low_stock\', \'test\')');
        DB::statement('ALTER TABLE shop_notify_notices DROP CONSTRAINT shop_notify_notices_kind_known');
        DB::statement('ALTER TABLE shop_notify_notices ALTER COLUMN kind TYPE varchar(16)');
        DB::statement("ALTER TABLE shop_notify_notices ADD CONSTRAINT shop_notify_notices_kind_known CHECK (kind IN ('paid', 'cancelled', 'low_stock', 'test'))");
    }
};
