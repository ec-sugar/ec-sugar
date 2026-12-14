<?php

declare(strict_types=1);

namespace App\Core\Plugin;

use InvalidArgumentException;

/**
 * App のショップの画面のうち、お客さんが直に開く入口（お問い合わせのフォーム・お知らせの一覧・お気に入りなど）。
 * 管理画面のリンクの欄（ヘッダーのメニュー・ボタンの行き先）の候補に、使っている店でだけ出す。文字と行き先だけ。
 *
 * 行き先はその App のショップの経路（/p/<名前> とその下）か、検索に載せるページの頭（ShopPagesProvider の /<頭> とその下）だけ。
 * 頭がその App のものかは登録簿が確かめる（ここでは形だけ）。注文や会員ごとの画面（ID・トークンを持つ道）は入口にしない
 */
final readonly class ShopLink
{
    /** 文字の長さの上限（メニューの項目の名前に収まる長さ） */
    public const int LABEL_MAX = 20;

    /** 1 つの App が宣言できる入口の数 */
    public const int MAX_PER_APP = 3;

    public function __construct(
        public string $plugin,
        public string $label,
        public string $path,
    ) {
        $own = '#\A/p/'.preg_quote($plugin, '#').'(/[A-Za-z0-9_-]{1,60}){0,3}\z#';
        $pages = '#\A/[a-z][a-z0-9]*(-[a-z0-9]+)*(/[A-Za-z0-9_-]{1,60}){0,3}\z#';

        if ((preg_match($own, $path) !== 1 && (str_starts_with($path, '/p/') || preg_match($pages, $path) !== 1)) || strlen($path) > 200) {
            throw new InvalidArgumentException("App {$plugin} のショップの入口は、自分の /p/{$plugin} の下か、検索に載せるページの頭の下だけです");
        }

        if (trim($label) === '' || mb_strlen($label) > self::LABEL_MAX || preg_match('/\p{Cc}/u', $label) !== 0) {
            throw new InvalidArgumentException("App {$plugin} のショップの入口の文字は 1〜".self::LABEL_MAX.' 文字の 1 行です');
        }
    }

    /**
     * 頭（/p/ でない入口）の 1 つ目の区切り。/p/<名前> の下なら null
     */
    public function prefix(): ?string
    {
        if (str_starts_with($this->path, '/p/')) {
            return null;
        }

        return explode('/', $this->path)[1];
    }
}
