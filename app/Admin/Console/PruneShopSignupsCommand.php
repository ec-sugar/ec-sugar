<?php

declare(strict_types=1);

namespace App\Admin\Console;

use App\Admin\Models\ShopSignup;
use App\Admin\Services\ShopSignups;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * ショップの申し込み（ADR 0118）の使い終わった行を 1 時間ごとに消す（routes/console.php）。中央の表だけ。
 *
 * 消すのは、店を作る依頼に結び付かなかった申し込み（コードを確かめなかった・店の名前を決めなかった・もう店があるアドレスだった）で、
 * 始めてから STATUS_HOURS 時間（様子を聞ける期間）を過ぎたもの。暗号文とはいえメールアドレスの行を、使われないまま残さない（ADR 0010）。
 *
 * 依頼に結び付いた申し込みは消さない（利用規約に同意した時と、示していた URL の記録）
 */
final class PruneShopSignupsCommand extends Command
{
    protected $signature = 'admin:prune-signups';

    protected $description = 'ショップの申し込みのうち、店を作る依頼に結び付かなかった古い行を消す';

    public function handle(): int
    {
        $deleted = ShopSignup::query()->whereNull('shop_request_id')
            ->where('created_at', '<', CarbonImmutable::now()->subHours(ShopSignups::STATUS_HOURS))->delete();

        $this->info("使われなかった申し込み {$deleted} 件を削除しました");

        return self::SUCCESS;
    }
}
