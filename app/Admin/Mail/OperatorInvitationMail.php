<?php

declare(strict_types=1);

namespace App\Admin\Mail;

use App\Core\Mail\MailHeaderText;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 店の人の招待（ADR 0116）。招待を受けるリンク（合い言葉）を載せるので、キューに積む中身はアプリの鍵で暗号化する（ShouldBeEncrypted）。
 * 店の名前と招待した人の名前は店の側が決めた文字なので、件名と本文では 1 行に直す（MailHeaderText）
 */
final class OperatorInvitationMail extends Mailable implements ShouldBeEncrypted
{
    use Queueable;

    public function __construct(
        public readonly string $shopName,
        public readonly ?string $inviterName,
        public readonly string $levelLabel,
        public readonly string $link,
        public readonly CarbonImmutable $expiresAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[EC-SUGAR] 「'.MailHeaderText::line($this->shopName).'」の管理画面に招待されました');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.operator-invitation-text', with: [
            'shop' => MailHeaderText::line($this->shopName),
            // null は仕組みが出す招待（店を作った時の最初の店のオーナー）
            'inviter' => $this->inviterName === null ? null : MailHeaderText::line($this->inviterName),
            'level' => $this->levelLabel,
            'link' => $this->link,
            'expiresAt' => $this->expiresAt->setTimezone((string) config('app.display_timezone', 'Asia/Tokyo'))->format('Y年n月j日 H:i'),
        ]);
    }
}
