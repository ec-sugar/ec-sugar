<?php

declare(strict_types=1);

namespace App\Storefront\View;

/**
 * 入力欄 1 つの見せ方（核の部品 <x-storefront::input-field> が描く）。名前・値・誤りは呼ぶ側が決め、部品は表示だけ。
 * 注文の入力（ご依頼主・お届け先）と会員の届け先・贈り物の受け取りで同じ欄を使う（AddressInputs）
 */
final readonly class InputField
{
    /**
     * @param  string  $id  要素の id と data-test（buyer-name・address-name など）
     * @param  string  $name  送る名前（buyer[name]・address[name] など）
     * @param  string  $type  text・email・tel・select
     * @param  string|null  $postal  郵便番号から住所を入れる印（code・prefecture・city・line1。核の JavaScript が読む）
     * @param  list<string>  $options  select の選択肢（都道府県）
     * @param  string|null  $errorTest  誤りの文の data-test（会員の届け先の address-error-<項目> を保つため）
     * @param  bool  $wide  広い画面で 2 列ぶんの幅に置く（建物名・部屋番号）
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $value,
        public ?string $error,
        public string $label,
        public string $type = 'text',
        public ?string $autocomplete = null,
        public ?string $inputmode = null,
        public ?int $maxlength = null,
        public ?string $hint = null,
        public bool $optional = false,
        public bool $required = false,
        public ?string $postal = null,
        public array $options = [],
        public ?string $errorTest = null,
        public bool $wide = false,
    ) {}
}
