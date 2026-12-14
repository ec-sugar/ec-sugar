<?php

declare(strict_types=1);

namespace App\Admin\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * 店の申し込みのメール（ADR 0118）。コード（CODE）か、そのアドレスでもう店を作っている時の知らせ（ALREADY）。
 * コードを載せるので、キューに積む中身はアプリの鍵で暗号化する（ShouldBeEncrypted）。申し込んだ人が決めた文字は載せない
 */
final class ShopSignupMail extends Mailable implements ShouldBeEncrypted
{
    use Queueable;

    public const string CODE = 'code';

    public const string ALREADY = 'already';

    public function __construct(
        public readonly string $kind,
        public readonly ?string $code,
        public readonly string $adminUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->kind === self::CODE ? '[EC-SUGAR] ショップの申し込みの確認コード' : '[EC-SUGAR] ショップの申し込みについて');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.shop-signup-text', with: ['kind' => $this->kind, 'code' => $this->code, 'adminUrl' => $this->adminUrl]);
    }
}
