<?php

declare(strict_types=1);

namespace App\Core\Plugin;

use Closure;
use InvalidArgumentException;

/**
 * App が「店への通知」に出してほしい出来事の種類の宣言（ADR 0115）。宣言する App は自分の PluginDefinition の shopNotices に並べ、
 * 出来事が起きたら核の ShopNoticeRequests::raise で出す。通知を送るのは、通知を受ける App（PluginDefinition の receivesShopNotices。今は「店への通知」）。
 * App 同士は互いを知らない（核がつなぐ。MarketingConsent・ContentAccessProvider と同じ考え）。
 *
 * - 名前は「宣言した App の名前.種類」（例 member-groups.applied）。ほかの App の名前で始まる種類は登録簿が断る
 * - 通知の文に載るのは、件名（subject）・件数（count の答え。countLabel と一緒に）・管理画面の App の画面へのリンクだけ。
 *   お客さんの名前・会社名・メールなどは載せられない形にしてある（文は宣言の固定の文だけで、出来事ごとの文を渡す口が無い）
 * - count は店の文脈の中で、送る時に呼ぶ（審査待ちの数など。0 以上の整数）。無ければ件数の行を出さない
 */
final readonly class ShopNoticeKind
{
    /** 種類の名前の後ろ半分（英小文字で始まる英小文字・数字・_ の 24 文字まで） */
    public const string KEY = '/\A[a-z][a-z0-9_]{0,23}\z/';

    /** 1 つの App が宣言できる種類の数 */
    public const int MAX_PER_APP = 5;

    /** 見た目と中身をずらす文字・改行（設定の名前と件名に入れない） */
    private const string UNSAFE = '/[\p{Cc}\p{Cf}]/u';

    /**
     * @param  string  $label  通知を受ける App の設定の切り替えの名前（「法人・卸のお申し込みが届いたら通知する」。40 文字まで）
     * @param  string  $subject  通知の件名（「法人・卸のお申し込みが届きました」。40 文字まで）
     * @param  string  $help  切り替えの説明（200 文字まで）
     * @param  ?string  $countLabel  件数の行の名前（「審査待ちのお申し込み」。30 文字まで。count と一緒に渡す）
     * @param  ?Closure(): int  $count  今の件数
     */
    public function __construct(
        public string $plugin,
        public string $key,
        public string $label,
        public string $subject,
        public string $help,
        public ?string $countLabel = null,
        public ?Closure $count = null,
    ) {
        if (preg_match('/\A[a-z][a-z0-9-]{1,31}\z/', $plugin) !== 1 || preg_match(self::KEY, $key) !== 1) {
            throw new InvalidArgumentException("店への通知の種類の名前が違います: {$plugin}.{$key}");
        }

        foreach (['label' => [$label, 40], 'subject' => [$subject, 40], 'help' => [$help, 200], 'countLabel' => [$countLabel ?? '-', 30]] as $field => [$text, $max]) {
            if (trim($text) === '' || mb_strlen($text) > $max || preg_match(self::UNSAFE, $text) === 1) {
                throw new InvalidArgumentException("App {$plugin} の店への通知の種類 {$key}: {$field} は 1〜{$max} 文字で、改行や制御文字を入れません");
            }
        }

        if (($countLabel === null) !== ($count === null)) {
            throw new InvalidArgumentException("App {$plugin} の店への通知の種類 {$key}: countLabel と count は一緒に渡します");
        }
    }

    /**
     * 種類の名前（宣言した App の名前.種類）
     */
    public function name(): string
    {
        return "{$this->plugin}.{$this->key}";
    }

    /**
     * 通知を受ける App の設定の切り替えの名前（App の設定の名前の決まり〔32 文字まで〕に収まるよう、種類の名前のハッシュから作る）
     */
    public function settingKey(): string
    {
        return 'on_app_'.substr(hash('sha256', $this->name()), 0, 16);
    }

    /**
     * 今の件数（店の文脈の中で呼ぶ）。数えない種類は null
     */
    public function count(): ?int
    {
        return $this->count === null ? null : max(0, (int) ($this->count)());
    }
}
