<?php

declare(strict_types=1);

namespace App\Core\RateLimit;

use Normalizer;

/**
 * 数える時だけのメールアドレスの正規化（同じ人が、書き方を変えたアドレスで回数や数の上限を越えないように）。
 *
 * NFKC → ドメインを IDN の ASCII の形に（Symfony Mailer の IdnAddressEncoder と同じ指定）→ 小文字 → ローカル部の「+」より後を落とす。
 * gmail.com・googlemail.com はローカル部のドットも落とし、googlemail.com を gmail.com にそろえる。
 * ASCII の形にできないドメインはその形のまま（小文字にして）数える。**保存するメールとブラインドインデックスには使わない**。
 * 使う所: 入金待ちの注文の上限（店頭。ADR 0085）、ショップの申し込みの「1 つのメールアドレスで 1 店」と回数（管理画面。ADR 0118）
 */
final class CountingEmail
{
    /** ローカル部のドットを落とすドメイン（ドットの違いが同じ受信箱に届く） */
    private const array DOTLESS_DOMAINS = ['gmail.com', 'googlemail.com'];

    public static function of(string $email): string
    {
        $value = Normalizer::normalize(trim($email), Normalizer::FORM_KC);
        $value = $value === false ? trim($email) : trim($value);
        $at = strrpos($value, '@');

        if ($at === false) {
            return mb_strtolower($value);
        }

        $local = substr($value, 0, $at);
        $domain = substr($value, $at + 1);
        $ascii = preg_match('/[^\x00-\x7F]/', $domain) === 1
            ? idn_to_ascii($domain, IDNA_DEFAULT | IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46)
            : $domain;
        $domain = mb_strtolower($ascii === false ? $domain : $ascii);
        $local = mb_strtolower($local);
        $plus = strpos($local, '+');

        if ($plus !== false) {
            $local = substr($local, 0, $plus);
        }

        if (in_array($domain, self::DOTLESS_DOMAINS, true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return $local.'@'.$domain;
    }
}
