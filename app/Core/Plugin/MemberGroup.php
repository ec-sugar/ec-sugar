<?php

declare(strict_types=1);

namespace App\Core\Plugin;

use InvalidArgumentException;

/**
 * 会員が入っているグループ（ADR 0114）。印は確かめの画面の指紋とイベントに入る（名前・メールは入れない）
 */
final readonly class MemberGroup
{
    public function __construct(
        /** 印（英小文字・数字・ハイフンの 1〜40 文字。グループごとに変わらない） */
        public string $mark,
        /** 名前（画面に出す。1〜40 文字） */
        public string $name,
    ) {
        if (preg_match('/\A[a-z0-9][a-z0-9-]{0,39}\z/', $mark) !== 1) {
            throw new InvalidArgumentException('グループの印の形が違います');
        }

        if (trim($name) === '' || mb_strlen($name) > 40 || preg_match('/[\p{Cc}\p{Cf}]/u', $name) === 1) {
            throw new InvalidArgumentException('グループの名前は 1〜40 文字です');
        }
    }
}
