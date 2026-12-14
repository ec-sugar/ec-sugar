<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups;

/**
 * 法人・卸のお申し込みの欄を確かめる（会社名〔屋号〕は必須 100 文字・部署は任意 100 文字・電話は任意で 0 で始まる 10〜11 桁・ご利用の目的は任意 500 文字）。
 * 名前とメールは会員の台帳にあるので聞かない。HTML として扱わない（出すときはいつもエスケープ）が、見た目と中身をずらす文字
 * （制御文字・文字の向きを変える印・幅の無い空白・BOM）は断る（お問い合わせと同じ決まり）。前後の空白を落とし、改行は \n にそろえる。
 * 電話は全角の数字とハイフンも読み、数字だけにして持つ（注文の入力と同じ形）
 */
final readonly class ApplicationInput
{
    public const int COMPANY_MAX = 100;

    public const int DEPARTMENT_MAX = 100;

    public const int PURPOSE_MAX = 500;

    // 1 行の欄で断る文字（改行を含む制御文字・文字の向きを変える印・幅の無い空白と BOM。絵文字をつなぐ U+200D は通す）
    private const string LINE_UNSAFE = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}]/u';

    // ご利用の目的で断る文字（改行 \n のほかは 1 行の欄と同じ）
    private const string BLOCK_UNSAFE = '/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}]/u';

    // 注文の入力の電話番号と同じ形（0 で始まり、数字は 10〜11 桁。ハイフンはあってもなくてもよい）
    private const string PHONE = '/\A(?=(?:-?\d){10,11}\z)0\d{1,4}-?\d{1,4}-?\d{3,4}\z/';

    private function __construct(
        public string $company,
        public ?string $department,
        public ?string $phone,
        public ?string $purpose,
    ) {}

    /**
     * 確かめて形をそろえる。合わなければ欄の名前 => 一言
     *
     * @return self|array<string, string>
     */
    public static function from(mixed $company, mixed $department, mixed $phone, mixed $purpose): self|array
    {
        $company = self::text($company);
        $department = self::text($department);
        $purpose = self::text(is_string($purpose) ? str_replace("\t", ' ', $purpose) : $purpose);
        $phone = self::text($phone);
        $phone = is_string($phone) ? mb_convert_kana($phone, 'a') : null;

        $errors = array_filter([
            'company' => $company === '' ? '会社名・屋号を入力してください。' : self::problem($company, self::COMPANY_MAX, false, '会社名・屋号'),
            'department' => self::problem($department, self::DEPARTMENT_MAX, false, '部署'),
            'phone' => $phone === null ? '電話番号は文字で入力してください。'
                : ($phone !== '' && preg_match(self::PHONE, (string) preg_replace('/[‐－―ー−]/u', '-', $phone)) !== 1 ? '電話番号は 0 で始まる番号を入力してください（ハイフンは無くてもかまいません）。' : null),
            'purpose' => self::problem($purpose, self::PURPOSE_MAX, true, 'ご利用の目的'),
        ]);

        if ($errors !== [] || ! is_string($company) || ! is_string($department) || ! is_string($phone) || ! is_string($purpose)) {
            return $errors === [] ? ['company' => '文字で入力してください。'] : $errors;
        }

        $digits = (string) preg_replace('/\D/', '', $phone);

        return new self($company, $department === '' ? null : $department, $digits === '' ? null : $digits, $purpose === '' ? null : $purpose);
    }

    /**
     * 前後の空白を落とし、改行を \n にそろえる。無い欄は空、文字でない・壊れた文字は null（後で断る）
     */
    private static function text(mixed $value): ?string
    {
        if ($value === null) {
            return '';
        }

        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        // 前後の空白は全角の空白も落とす
        return (string) preg_replace('/\A[\s\x{3000}]+|[\s\x{3000}]+\z/u', '', str_replace(["\r\n", "\r"], "\n", $value));
    }

    private static function problem(?string $value, int $max, bool $multiline, string $label): ?string
    {
        if ($value === null) {
            return "{$label}は文字で入力してください。";
        }

        if (mb_strlen($value) > $max) {
            return "{$label}は {$max} 文字までで入力してください。";
        }

        if (preg_match($multiline ? self::BLOCK_UNSAFE : self::LINE_UNSAFE, $value) === 1) {
            return "{$label}に使えない文字が入っています。";
        }

        return null;
    }
}
