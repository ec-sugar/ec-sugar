<?php

declare(strict_types=1);

namespace App\Admin\Jobs;

use App\Admin\Services\ShopProvisioning;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * 店を作る依頼を進める（ADR 0117）。店とその DB を作るのは、この queue の仕事だけ（Web の要求の中では作らない）。
 *
 * 1 回だけ（tries 1）・85 秒で打ち切る。キューの retry_after（90 秒）より短くして、作っている途中の仕事がもう一度取り出されないようにする。
 * 打ち切られた・落ちたら failed() が作りかけを片付けて依頼を失敗にする。中身は依頼の ID だけ（アドレスは依頼の行の暗号文）
 */
final class ProvisionShop implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 85;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $requestId)
    {
        // 依頼の行を置いたトランザクションが確定してから取り出す
        $this->afterCommit();
    }

    public function handle(ShopProvisioning $provisioning): void
    {
        $provisioning->run($this->requestId);
    }

    public function failed(Throwable $reason): void
    {
        app(ShopProvisioning::class)->abandon($this->requestId, $reason);
    }
}
