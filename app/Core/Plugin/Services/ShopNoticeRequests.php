<?php

declare(strict_types=1);

namespace App\Core\Plugin\Services;

use App\Core\Event\EventStore;
use App\Core\Plugin\PluginRegistry;
use InvalidArgumentException;

/**
 * App が宣言した店への通知の種類（ShopNoticeKind）を出す口（ADR 0115）。宣言した App が、出来事の状態の変更と同じトランザクションで呼ぶ。
 *
 * 出すと記録 `plugin.shop_notice`（集約は shop_notice、ID は出来事の相手の ID。中身は種類の名前だけ）が残り、コミットの後に
 * 通知を受ける App（「店への通知」）の受け手へ届く。送るかどうか（種類ごとの切り替え・宛先）は受ける App が決める。
 *
 * - 宣言していない種類は断る（作り間違い。InvalidArgumentException）
 * - 宣言した App か、通知を受ける App のどれも、その店で使っていなければ何も残さない（受ける App の受け手も、届いた時にもう一度確かめる）
 * - 記録に入れるのは種類の名前と ID だけ（平文の個人情報を入れない。ADR 0010）
 */
final class ShopNoticeRequests
{
    public const string TYPE = 'plugin.shop_notice';

    public function __construct(
        private readonly PluginRegistry $registry,
        private readonly PluginStates $states,
        private readonly EventStore $events,
    ) {}

    /**
     * @param  string  $kind  宣言した種類の名前（App の名前.種類）
     * @param  string  $ref  出来事の相手の ID（ULID。同じ ID の通知は、受ける App が宛先ごとに 1 回だけ送る）
     * @return bool 記録を残したか
     */
    public function raise(string $kind, string $ref, ?string $actor = null): bool
    {
        $declared = $this->registry->shopNoticeKinds()[$kind] ?? null;

        if ($declared === null) {
            throw new InvalidArgumentException("宣言されていない店への通知の種類です: {$kind}");
        }

        if (preg_match('/\A[0-9a-hjkmnp-tv-z]{26}\z/i', $ref) !== 1) {
            throw new InvalidArgumentException('店への通知の相手の ID は ULID です');
        }

        if (! $this->usable($kind)) {
            return false;
        }

        $this->events->append(self::TYPE, 'shop_notice', strtolower($ref), ['kind' => $kind], $actor);

        return true;
    }

    /**
     * その種類の通知が今この店で届くか: 種類が宣言されていて、宣言した App を使っていて、通知を受ける App を 1 つ以上使っている（店の文脈の中で）
     */
    public function usable(string $kind): bool
    {
        $declared = $this->registry->shopNoticeKinds()[$kind] ?? null;

        if ($declared === null || ! $this->states->enabled($declared->plugin)) {
            return false;
        }

        foreach ($this->registry->all() as $plugin) {
            if ($plugin->receivesShopNotices && $this->states->enabled($plugin->name)) {
                return true;
            }
        }

        return false;
    }
}
