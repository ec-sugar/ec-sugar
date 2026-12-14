<?php

declare(strict_types=1);

namespace EcSugar\PluginMemberGroups;

use App\Core\Event\EventStore;
use App\Core\Listing\Models\Listing;
use App\Core\Listing\Models\ListingVariant;
use App\Core\Party\Models\CustomerAccount;
use App\Core\Plugin\MemberPricing;
use EcSugar\PluginMemberGroups\Models\Group;
use EcSugar\PluginMemberGroups\Models\GroupListing;
use EcSugar\PluginMemberGroups\Models\GroupMember;
use EcSugar\PluginMemberGroups\Models\GroupPrice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 会員グループの書き込みと読み出し（ADR 0114）。グループ・会員・卸価格・グループだけの商品はお金に効くので、
 * 書き込みは EventStore::lock() → 行の錠 → 同じトランザクションでイベント（member_group.*。名前・メールは入れない。グループの名前は店が付けた名前なので入れる）
 */
final class Groups
{
    /** グループの数の上限（App の画面の絞り込みを「グループ」「会員」「審査待ち」「卸価格の CSV の取り込み」の 4 つにまとめたので、絞り込みの数に縛られない） */
    public const int MAX_GROUPS = 20;

    /** 卸価格の上限（定価の入力と同じ。表の決まりと同じ） */
    public const int MAX_AMOUNT = 99_999_999;

    public function __construct(private readonly EventStore $events) {}

    /**
     * @return list<Group> 並びの順
     */
    public function all(): array
    {
        return Group::query()->orderBy('position')->orderBy('id')->get()->all();
    }

    public function create(string $name, string $actor): Group
    {
        $name = self::name($name);

        return DB::transaction(function () use ($name, $actor): Group {
            $this->events->lock();

            if (Group::query()->count() >= self::MAX_GROUPS) {
                throw ValidationException::withMessages(['name' => 'グループは '.self::MAX_GROUPS.' 個までです。']);
            }

            if (Group::query()->where('name', $name)->exists()) {
                throw ValidationException::withMessages(['name' => '同じ名前のグループがあります。']);
            }

            $group = Group::query()->create(['name' => $name, 'position' => (int) Group::query()->max('position') + 1]);
            $this->events->append('member_group.created', 'member_group', $group->id, ['name' => $name], $actor);

            return $group;
        });
    }

    public function rename(string $groupId, string $name, string $actor): void
    {
        $name = self::name($name);

        DB::transaction(function () use ($groupId, $name, $actor): void {
            $this->events->lock();
            $group = Group::query()->whereKey($groupId)->lockForUpdate()->first() ?? throw ValidationException::withMessages(['name' => 'グループが見つかりません。']);

            if ($group->name === $name) {
                return;
            }

            if (Group::query()->where('name', $name)->whereKeyNot($groupId)->exists()) {
                throw ValidationException::withMessages(['name' => '同じ名前のグループがあります。']);
            }

            $group->update(['name' => $name]);
            $this->events->append('member_group.renamed', 'member_group', $group->id, ['name' => $name], $actor);
        });
    }

    /**
     * グループを消す。会員・グループだけの商品が残っていれば断る（卸価格は一緒に消える）
     */
    public function delete(string $groupId, string $actor): void
    {
        DB::transaction(function () use ($groupId, $actor): void {
            $this->events->lock();
            $group = Group::query()->whereKey($groupId)->lockForUpdate()->first();

            if ($group === null) {
                return;
            }

            if (GroupMember::query()->where('group_id', $groupId)->exists() || GroupListing::query()->where('group_id', $groupId)->exists()) {
                throw ValidationException::withMessages(['group' => '会員か、このグループだけに表示する商品が残っています。先に外してから削除してください。']);
            }

            GroupPrice::query()->where('group_id', $groupId)->delete();
            $group->delete();
            $this->events->append('member_group.deleted', 'member_group', $groupId, [], $actor);
        });
    }

    /**
     * 会員をグループに入れる（ほかのグループにいれば移す）
     */
    public function join(string $customerAccountId, string $groupId, string $actor): void
    {
        DB::transaction(function () use ($customerAccountId, $groupId, $actor): void {
            $this->events->lock();
            $account = CustomerAccount::query()->whereKey($customerAccountId)->lockForUpdate()->first();

            if ($account === null || ! self::isMember($account)) {
                throw ValidationException::withMessages(['customer' => '会員だけをグループに入れられます。']);
            }

            Group::query()->whereKey($groupId)->lockForUpdate()->first() ?? throw ValidationException::withMessages(['group' => 'グループが見つかりません。']);
            $row = GroupMember::query()->whereKey($customerAccountId)->lockForUpdate()->first();

            if ($row?->group_id === $groupId) {
                return;
            }

            GroupMember::query()->updateOrCreate(['customer_account_id' => $customerAccountId], ['group_id' => $groupId]);
            $this->events->append('member_group.member_joined', 'customer_account', $customerAccountId, ['group' => strtolower($groupId), 'from' => $row === null ? null : strtolower($row->group_id)], $actor);
        });
    }

    /**
     * 会員をグループから外す
     */
    public function leave(string $customerAccountId, string $actor): void
    {
        DB::transaction(function () use ($customerAccountId, $actor): void {
            $this->events->lock();
            $row = GroupMember::query()->whereKey($customerAccountId)->lockForUpdate()->first();

            if ($row === null) {
                return;
            }

            $row->delete();
            $this->events->append('member_group.member_left', 'customer_account', $customerAccountId, ['group' => strtolower($row->group_id)], $actor);
        });
    }

    /**
     * 会員の入っているグループ。会員でなくなった台帳（退会・止めた・まとめた）はグループなし（行は残るが特典は無い）
     */
    public function groupOf(string $customerAccountId): ?Group
    {
        $row = DB::table('member_groups_members')
            ->join('customer_accounts', 'customer_accounts.id', '=', 'member_groups_members.customer_account_id')
            ->join('member_groups_groups', 'member_groups_groups.id', '=', 'member_groups_members.group_id')
            ->where('member_groups_members.customer_account_id', $customerAccountId)
            ->whereNotNull('customer_accounts.member_since')
            ->whereNull('customer_accounts.disabled_at')
            ->whereNull('customer_accounts.merged_into_id')
            ->value('member_groups_groups.id');

        return $row === null ? null : Group::query()->find($row);
    }

    /**
     * そのグループの種類ごとの卸価格
     *
     * @param  list<string>  $variantIds
     * @return array<string, int>
     */
    public function prices(string $groupId, array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        return GroupPrice::query()->where('group_id', $groupId)->whereIn('variant_id', $variantIds)->pluck('amount', 'variant_id')
            ->map(static fn (mixed $amount): int => (int) $amount)->all();
    }

    /**
     * 商品の種類 × グループの卸価格（商品の画面の欄・CSV の書き出し）
     *
     * @return array<string, array<string, int>> 種類 => グループ => 額
     */
    public function pricesOfListing(string $listingId): array
    {
        $result = [];

        foreach (GroupPrice::query()->where('listing_id', $listingId)->get() as $row) {
            $result[$row->variant_id][$row->group_id] = $row->amount;
        }

        return $result;
    }

    /**
     * 種類 × グループの卸価格を決める（null で外す）。形が違えば ValidationException（$field の名前で）
     */
    public function setPrice(ListingVariant $variant, string $groupId, ?int $amount, string $actor, string $field = 'amount'): void
    {
        if ($amount !== null && ($amount < 1 || $amount > self::MAX_AMOUNT)) {
            throw ValidationException::withMessages([$field => '卸価格は 1〜'.number_format(self::MAX_AMOUNT).' 円で入力してください。']);
        }

        DB::transaction(function () use ($variant, $groupId, $amount, $actor, $field): void {
            $this->events->lock();
            Group::query()->whereKey($groupId)->lockForUpdate()->first() ?? throw ValidationException::withMessages([$field => 'グループが見つかりません。']);
            ListingVariant::query()->whereKey($variant->id)->lockForUpdate()->first() ?? throw ValidationException::withMessages([$field => '種類が見つかりません。']);
            $query = GroupPrice::query()->where('variant_id', $variant->id)->where('group_id', $groupId);
            $now = $query->clone()->lockForUpdate()->value('amount');

            if (($now === null ? null : (int) $now) === $amount) {
                return;
            }

            if ($amount === null) {
                $query->delete();
            } elseif ($now === null) {
                GroupPrice::query()->create(['variant_id' => $variant->id, 'group_id' => $groupId, 'listing_id' => $variant->listing_id, 'amount' => $amount]);
            } else {
                $query->update(['amount' => $amount, 'updated_at' => now()]);
            }

            $this->events->append('member_group.price_set', 'listing_variant', $variant->id, ['group' => strtolower($groupId), 'amount' => $amount], $actor);
        });
    }

    /**
     * 商品を見せる相手（null は誰にでも、グループの ID はそのグループの会員だけ）
     */
    public function visibility(string $listingId): ?string
    {
        $group = GroupListing::query()->whereKey($listingId)->value('group_id');

        return $group === null ? null : (string) $group;
    }

    public function setVisibility(Listing $listing, ?string $groupId, string $actor, string $field = 'visibility'): void
    {
        DB::transaction(function () use ($listing, $groupId, $actor, $field): void {
            $this->events->lock();

            if ($groupId !== null) {
                Group::query()->whereKey($groupId)->lockForUpdate()->first() ?? throw ValidationException::withMessages([$field => '表示する相手を選び直してください。']);
            }

            $row = GroupListing::query()->whereKey($listing->id)->lockForUpdate()->first();

            if ($row?->group_id === $groupId) {
                return;
            }

            if ($groupId === null) {
                GroupListing::query()->whereKey($listing->id)->delete();
            } else {
                if ($row === null && GroupListing::query()->count() >= MemberPricing::MAX_HIDDEN) {
                    throw ValidationException::withMessages([$field => 'グループだけに表示する商品は '.number_format(MemberPricing::MAX_HIDDEN).' 点までです。']);
                }

                GroupListing::query()->updateOrCreate(['listing_id' => $listing->id], ['group_id' => $groupId]);
            }

            $this->events->append('member_group.listing_restricted', 'listing', $listing->id, ['group' => $groupId === null ? null : strtolower($groupId)], $actor);
        });
    }

    /**
     * 見る人に見せない商品。App を使っていない時は、決めた商品の全部を誰にも見せない（使うのをやめた時に、グループだけの商品を誰にでも見せない）
     *
     * @return list<string>
     */
    public function hiddenFrom(?string $viewerGroupId, bool $enabled): array
    {
        return GroupListing::query()
            ->when($enabled && $viewerGroupId !== null, static fn ($q) => $q->where('group_id', '<>', $viewerGroupId))
            ->orderBy('listing_id')->limit(MemberPricing::MAX_HIDDEN)->pluck('listing_id')->map(static fn (mixed $id): string => (string) $id)->all();
    }

    private static function isMember(CustomerAccount $account): bool
    {
        return $account->member_since !== null && $account->disabled_at === null && $account->merged_into_id === null;
    }

    private static function name(string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 40 || preg_match('/[\p{Cc}\p{Cf}]/u', $name) === 1) {
            throw ValidationException::withMessages(['name' => 'グループの名前は 1〜40 文字で入力してください。']);
        }

        return $name;
    }
}
