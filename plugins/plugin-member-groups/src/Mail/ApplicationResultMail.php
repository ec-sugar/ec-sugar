<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups\Mail;

use App\Core\Mail\RecordsMail;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * 法人・卸のお申し込みの結果のお知らせ（ADR 0114 の 5。承認した・お断りした）。文の形だけ。
 * 載せるのは店の名前・結果・マイページの画面のリンクだけで、グループの名前・会社名など、お申し込みの中身は載せない
 */
final class ApplicationResultMail extends Mailable
{
    use RecordsMail;

    public const array SUBJECTS = [
        'approved' => '法人・卸のお申し込みを承認しました',
        'declined' => '法人・卸のお申し込みについて',
    ];

    public function __construct(
        public readonly string $result,
        public readonly string $shopName,
        public readonly string $pageUrl,
    ) {
        if (! isset(self::SUBJECTS[$result])) {
            throw new InvalidArgumentException('お申し込みの結果の種類が違います');
        }
    }

    public function envelope(): Envelope
    {
        // 差出人の名前は店の名前（改行は取り除く）。アドレスは運営の送信用
        $shop = self::line($this->shopName);

        return new Envelope(from: new Address((string) config('mail.from.address'), $shop), subject: '['.$shop.'] '.self::SUBJECTS[$this->result]);
    }

    public function content(): Content
    {
        // 文の形（text/plain）は HTML として読まれないので、& や < をそのまま見せるため HtmlString で渡す
        $raw = static fn (string $text): HtmlString => new HtmlString($text);

        return new Content(text: 'member-groups::mail.result-text', with: [
            'result' => $this->result,
            'text' => ['shopName' => $raw(self::line($this->shopName)), 'pageUrl' => $raw($this->pageUrl)],
        ]);
    }

    /**
     * メールの記録の種類（ADR 0095）
     */
    public function recordKind(): string
    {
        return 'member-groups.'.$this->result;
    }
}
