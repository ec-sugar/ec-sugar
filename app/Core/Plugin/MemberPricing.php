<?php

declare(strict_types=1);

namespace App\Core\Plugin;

use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\ListingVariant;
use App\Core\Plugin\Contracts\MemberPriceGate;
use App\Core\Plugin\Contracts\MemberPricingHandler;
use App\Core\Plugin\Services\PluginStates;
use App\Core\Transaction\LineDraft;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * 会員の値段（ADR 0114）の核の側。会員の値段の口（MemberPricingHandler）を持つ App に聞く窓口。
 *
 * - グループ（groupOf）と種類の単価（prices・unitAmount）: ショップの窓口（Catalog）が札・商品の画面・カートに、注文の確定（PlaceOrder）が明細の単価に使う。
 *   **表示と請求は必ずこの窓口の同じ答えを使う**（片方だけだと見せた値段と請求が違う）
 * - 見せない商品（hiddenListings）: ショップの窓口が一覧・検索・商品の画面・カート・注文の確定から除く（会員ランクの見せない商品と足し合わせる）
 *
 * 単価とグループは、App が落ちたら無し（定価で見せる。注文の確定は確かめの画面の指紋が違って止まる）。
 * 見せない商品は、App が落ちたら誤りをそのまま上げる（グループだけの商品を誰にでも見せるより、画面の誤りの方がよい）。
 * 答えは同じ要求の中で覚える（scoped）。注文の確定は錠を取った後に forget() で読み直す
 */
final class MemberPricing
{
    /** 見せない商品の数の上限（会員ランクと同じ） */
    public const int MAX_HIDDEN = MemberBenefits::MAX_HIDDEN;

    /** @var array<string, MemberGroup|null> 店と会員 => グループ */
    private array $groups = [];

    /** @var array<string, array<string, int|null>> 店と会員 => 種類 => 単価（差し替えが無ければ null） */
    private array $prices = [];

    /** @var array<string, bool> 店と見る人 => 値段を隠すか（店まるごと卸の店） */
    private array $gates = [];

    /** 値段を隠す時の既定の案内の文（App の文が空・長すぎる時） */
    public const string DEFAULT_NOTICE = '会員さま限定の価格です';

    public function __construct(
        private readonly PluginRegistry $plugins,
        private readonly PluginStates $states,
    ) {}

    /**
     * 覚えた答えを捨てる（注文の確定で、錠を取った後に読み直すため）
     */
    public function forget(): void
    {
        $this->groups = [];
        $this->prices = [];
        $this->gates = [];
    }

    /**
     * 会員の値段の口を持つ App（入っていなければ null）と、この店で使っているか
     *
     * @return array{0: MemberPricingHandler, 1: bool}|null
     */
    private function handler(): ?array
    {
        $plugin = $this->plugins->memberPricingPlugin();

        return $plugin?->memberPricing === null || tenant() === null ? null : [$plugin->memberPricing, $this->states->enabled($plugin->name)];
    }

    private static function key(string $customerAccountId): string
    {
        return tenant()?->getTenantKey().'|'.$customerAccountId;
    }

    /**
     * ログインした会員のグループ（ゲスト・App を使っていない・入っていなければ null）
     */
    public function groupOf(?string $customerAccountId): ?MemberGroup
    {
        [$handler, $enabled] = $this->handler() ?? [null, false];

        if ($customerAccountId === null || $handler === null || ! $enabled) {
            return null;
        }

        $key = self::key($customerAccountId);

        if (array_key_exists($key, $this->groups)) {
            return $this->groups[$key];
        }

        try {
            $group = $handler->groupOf($customerAccountId);
        } catch (Throwable $e) {
            Log::error('会員のグループを読めなかった', ['error' => $e::class]);
            $group = null;
        }

        return $this->groups[$key] = $group;
    }

    /**
     * ログインした会員に出す種類ごとの単価（差し替えのある種類だけ。グループに入っていなければ空）
     *
     * @param  list<string>  $variantIds
     * @return array<string, int>
     */
    public function prices(?string $customerAccountId, array $variantIds): array
    {
        if ($variantIds === [] || $this->groupOf($customerAccountId) === null) {
            return [];
        }

        [$handler] = $this->handler() ?? [null];
        $key = self::key((string) $customerAccountId);
        $known = $this->prices[$key] ?? [];
        $missing = array_values(array_unique(array_filter($variantIds, static fn (string $id): bool => ! array_key_exists($id, $known))));

        foreach (array_chunk($missing, MemberPricingHandler::MAX_VARIANTS) as $chunk) {
            try {
                $answer = $handler?->variantPrices((string) $customerAccountId, $chunk) ?? [];
            } catch (Throwable $e) {
                Log::error('会員の値段を読めなかった', ['error' => $e::class]);
                $answer = [];
            }

            foreach ($chunk as $id) {
                $amount = $answer[$id] ?? null;
                // 形の違う答えは使わない（定価にする）。単価は 0 以上・明細の上限まで
                $known[$id] = is_int($amount) && $amount >= 0 && $amount <= LineDraft::MAX_AMOUNT ? $amount : null;
            }
        }

        $this->prices[$key] = $known;
        $result = [];

        foreach ($variantIds as $id) {
            if (($known[$id] ?? null) !== null) {
                $result[$id] = $known[$id];
            }
        }

        return $result;
    }

    /**
     * その会員に出す種類の単価（差し替えがあればその額、無ければ定価。固定価格でなければ null）
     */
    public function unitAmount(?string $customerAccountId, Listing $listing, ListingVariant $variant): ?int
    {
        $price = $variant->price($listing);

        if ($price === null) {
            return null;
        }

        return $this->prices($customerAccountId, [$variant->id])[$variant->id] ?? $price;
    }

    /**
     * 見る人に見せない商品の ID（App が入っていなければ空）。$customerAccountId はログインした会員の台帳（ゲストは null）
     *
     * @return list<string>
     */
    public function hiddenListings(?string $customerAccountId): array
    {
        [$handler, $enabled] = $this->handler() ?? [null, false];

        if ($handler === null) {
            return [];
        }

        $ids = $handler->hiddenListings($customerAccountId, $enabled);

        if (count($ids) > self::MAX_HIDDEN) {
            throw new InvalidArgumentException('見せない商品が多すぎる');
        }

        return array_values(array_filter($ids, static fn (string $id): bool => preg_match('/\A[0-9a-hjkmnp-tv-z]{26}\z/', $id) === 1));
    }

    /**
     * 見る人に値段を見せず、売らないか（店まるごと卸の店。ADR 0114）。App が入っていない・口を持たなければ false。
     * App を使っていない時も聞く（卸の店の設定のまま止めた店で、値段を誰にでも見せないため）。誤りはそのまま上げる
     */
    public function pricesHidden(?string $customerAccountId): bool
    {
        $gate = $this->gate();

        if ($gate === null) {
            return false;
        }

        $key = tenant()?->getTenantKey().'|'.($customerAccountId ?? '');

        return $this->gates[$key] ??= $gate[0]->pricesHidden($customerAccountId, $gate[1]);
    }

    /**
     * 値段の代わりに出す案内の文（口を持たない・空・長すぎる・読めなければ既定の文）
     */
    public function priceNotice(): string
    {
        try {
            $notice = trim((string) ($this->gate()[0] ?? null)?->priceNotice());
        } catch (Throwable $e) {
            Log::error('値段の代わりの案内を読めなかった', ['error' => $e::class]);
            $notice = '';
        }

        return $notice === '' || mb_strlen($notice) > MemberPriceGate::MAX_NOTICE || preg_match('/[\x00-\x1F\x7F]/u', $notice) === 1 ? self::DEFAULT_NOTICE : $notice;
    }

    /**
     * @return array{0: MemberPriceGate, 1: bool}|null
     */
    private function gate(): ?array
    {
        [$handler, $enabled] = $this->handler() ?? [null, false];

        return $handler instanceof MemberPriceGate ? [$handler, $enabled] : null;
    }
}
