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
 * 運営の立ち入りの知らせ（ADR 0116 の 4）。店の人のいる店に運営が入った日に 1 回、その店の店のオーナーへ。
 * 何を見たかは載せない（店の管理画面のホームと、運営の監査ログにある）。宛先と名前が入るのでキューの中身は暗号化する
 */
final class OperatorShopEntryMail extends Mailable implements ShouldBeEncrypted
{
    use Queueable;

    public function __construct(
        public readonly string $ownerName,
        public readonly string $shopName,
        public readonly string $operatorName,
        public readonly CarbonImmutable $enteredAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[EC-SUGAR] 運営が「'.MailHeaderText::line($this->shopName).'」の管理画面を開きました');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.operator-shop-entry-text', with: [
            'owner' => MailHeaderText::line($this->ownerName),
            'shop' => MailHeaderText::line($this->shopName),
            'operator' => MailHeaderText::line($this->operatorName),
            'enteredAt' => $this->enteredAt->setTimezone((string) config('app.display_timezone', 'Asia/Tokyo'))->format('Y年n月j日 H:i'),
            'adminUrl' => (string) config('admin.url'),
        ]);
    }
}
