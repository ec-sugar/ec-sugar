<?php

declare(strict_types=1);

namespace App\Admin\Services;

use App\Admin\Jobs\ProvisionShop;
use App\Admin\Models\Operator;
use App\Admin\Models\ShopRequest;
use App\Core\RateLimit\CountingEmail;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * 店を作る依頼（SaaS の区切り 3、ADR 0117）。
 *
 * - Web（管理画面は request()、申し込みは ShopSignups から place() と announce()）は依頼の行を置くだけ。店とその DB を作るのは queue の仕事（ProvisionShop → run()）
 * - 依頼を置く時と作る時の両方で、ShopCreator の決まり（ID・名前・ホスト・もうある店）を確かめる
 * - 上限: 1 日の依頼の数と、全部の店の数（作る途中の依頼を含む）。数えて置くのは 1 つの錠の中（2 つ同時に置いても越えない）
 * - 作れたら、最初の店のオーナーへ招待を送る（仕組みが出す招待。ShopInvitations）
 */
final class ShopProvisioning
{
    /** 依頼を数えて置く間の錠（中央 DB の advisory lock） */
    private const int REQUEST_LOCK = 0x5E_C0_A2;

    public const string SOURCE_ADMIN = 'admin';

    public const string SOURCE_SIGNUP = 'signup';

    public function __construct(
        private readonly ShopCreator $creator,
        private readonly ShopInvitations $invitations,
        private readonly AuditLog $audit,
    ) {}

    /**
     * 依頼を置く（管理画面の運営のオーナーから）。断る理由は AccessRuleException（見せてよい文）
     */
    public function request(string $id, string $name, string $domain, string $ownerEmail, ?Operator $by, ?string $ip = null): ShopRequest
    {
        $request = $this->place($id, $name, $domain, $ownerEmail, $by, self::SOURCE_ADMIN);
        $this->announce($request, $by, $ip);

        return $request;
    }

    /**
     * 依頼の行を置くだけ（記録と queue の仕事は announce）。申し込み（ShopSignups）は、自分のトランザクションの中でこれを呼び、
     * 確定した後に announce を呼ぶ（確定の前に仕事を積むと、queue が行を見つけられずに依頼が待ったままになる）
     *
     * @param  string  $source  どこから来た依頼か。1 日の数の上限は入口ごとに数える（申し込みが運営の分を使い切らない）。
     *                          申し込みは 1 つのメールアドレスで 1 店まで
     */
    public function place(string $id, string $name, string $domain, string $ownerEmail, ?Operator $by, string $source): ShopRequest
    {
        $name = trim($name);
        $email = Operator::normalizeEmail($ownerEmail);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('最初の店のオーナーのメールアドレスの形式が不正です');
        }

        if (! in_array($source, [self::SOURCE_ADMIN, self::SOURCE_SIGNUP], true)) {
            throw new InvalidArgumentException('依頼の入口が不正です');
        }

        $signup = $source === self::SOURCE_SIGNUP;
        $connection = (new ShopRequest)->getConnectionName();

        return DB::connection($connection)->transaction(function () use ($connection, $id, $name, $domain, $email, $by, $source, $signup): ShopRequest {
            DB::connection($connection)->select('SELECT pg_advisory_xact_lock(?)', [self::REQUEST_LOCK]);

            // 申し込みの決まり（装える名前など）は、アドレスの 1 段目で見る
            $problem = ShopCreator::problemForNew($id, $name, $domain) ?? ($signup ? ShopCreator::signupLabelProblem(explode('.', $domain)[0]) : null);

            if ($problem !== null) {
                throw new AccessRuleException($problem);
            }

            if (ShopRequest::query()->whereIn('status', ['queued', 'creating'])->where(fn ($q) => $q->where('tenant_id', $id)->orWhere('domain', $domain))->exists()) {
                throw new AccessRuleException($signup ? 'このアドレスは、いまほかの申し込みが使っています' : '同じ店の ID かホスト名の依頼を、いま作っています');
            }

            $index = Operator::emailIndex($email);
            $countIndex = self::countIndex($email);

            if ($signup && $this->hasSignupShop($countIndex)) {
                throw new AccessRuleException('このメールアドレスでは、もう店を作っています（1 つのメールアドレスで 1 店まで）');
            }

            $perDay = (int) config($signup ? 'admin.signup.shops_per_day' : 'admin.shop_requests_per_day');

            if (ShopRequest::query()->where('source', $source)->where('created_at', '>', CarbonImmutable::now()->subDay())->count() >= $perDay) {
                throw new AccessRuleException($signup
                    ? '今日の申し込みの受け付けは終わりました。明日もう一度お試しください'
                    : "今日はこれ以上店を作れません（1 日 {$perDay} 件まで）。明日もう一度お試しください");
            }

            $max = (int) config('admin.max_shops');

            // 申し込みには、運営が作る分の余白を残す（申し込みだけで店の数の上限を使い切らせない）
            $room = $signup ? max(0, (int) config('admin.signup.keep_free')) : 0;

            if (Tenant::query()->count() + ShopRequest::query()->whereIn('status', ['queued', 'creating'])->count() >= $max - $room) {
                throw new AccessRuleException($signup ? 'いまは新しい店の申し込みを受け付けられません' : "店の数が上限（{$max} 店）に達しています");
            }

            $request = new ShopRequest([
                'tenant_id' => $id,
                'domain' => $domain,
                'name' => $name,
                'owner_email' => $email,
                'owner_email_index' => $index,
                'requested_by' => $by?->id,
            ]);
            $request->source = $source;
            $request->owner_count_index = $countIndex;
            $request->save();

            return $request;
        });
    }

    /**
     * 置いた依頼を記録し、queue の仕事を積む（依頼の行が確定した後に呼ぶ）
     */
    public function announce(ShopRequest $request, ?Operator $by, ?string $ip = null): void
    {
        // 記録にアドレスを残さない（依頼の ID から引ける）
        $this->audit->record('shop.requested', $by, ['request' => $request->id, 'domain' => $request->domain, 'source' => $request->source], tenantId: null, ip: $ip);

        try {
            ProvisionShop::dispatch($request->id);
        } catch (Throwable $e) {
            // queue に積めなかった依頼を「待っている」のまま残さない（店の ID・ホスト・そのアドレスの申し込み・店の数の 1 枠を塞ぎ続ける）
            report($e);
            $this->finish($request, 'failed', '店を作る準備ができませんでした。お手数ですが、もう一度お試しください');
        }
    }

    /**
     * 数える時だけの正規化をしたメールアドレスの HMAC（注文の数え方と同じ正規化: + より後ろ・Gmail のドットを落とす）。
     * 保存するアドレスと検索用の HMAC（owner_email_index）とは別
     */
    public static function countIndex(string $email): string
    {
        return Operator::emailIndex(CountingEmail::of($email));
    }

    /**
     * そのメールアドレス（countIndex の印）の申し込みで作った店が、もうあるか（待っている・作っている依頼と、作った店が今もあるもの。
     * 作れなかった依頼と、消した店は数えない）
     */
    public function hasSignupShop(string $countIndex): bool
    {
        $requests = ShopRequest::query()->where('source', self::SOURCE_SIGNUP)->where('owner_count_index', $countIndex)->whereIn('status', ['queued', 'creating', 'created'])->get(['tenant_id', 'status']);

        if ($requests->contains(static fn (ShopRequest $r): bool => $r->status !== 'created')) {
            return true;
        }

        return $requests->isNotEmpty() && Tenant::query()->whereIn('id', $requests->pluck('tenant_id')->all())->exists();
    }

    /**
     * 依頼を進める（queue の仕事から。待っている依頼だけ。2 回呼ばれても 1 回だけ作る）
     */
    public function run(string $requestId): void
    {
        $request = DB::connection((new ShopRequest)->getConnectionName())->transaction(static function () use ($requestId): ?ShopRequest {
            $request = ShopRequest::query()->whereKey($requestId)->lockForUpdate()->first();

            if ($request === null || $request->status !== 'queued') {
                return null;
            }

            $request->forceFill(['status' => 'creating', 'started_at' => CarbonImmutable::now()])->save();

            return $request;
        });

        if ($request === null) {
            return;
        }

        // 置いた後に同じ ID やホストの店ができたかもしれない。作る直前にもう一度確かめる
        $problem = ShopCreator::problemForNew($request->tenant_id, $request->name, $request->domain);

        if ($problem !== null) {
            $this->finish($request, 'failed', $problem);

            return;
        }

        try {
            $this->creator->create($request->tenant_id, $request->name, $request->domain, 'shop-request:'.$request->id);
        } catch (ShopCreationFailed $e) {
            report($e->getPrevious() ?? $e);
            $this->finish($request, 'failed', $e->cleaned === false ? '店を作れず、作りかけを片付けられませんでした（運営が確認します）' : '店を作れませんでした（作りかけは片付けました）');

            return;
        }

        $this->invitations->invite($request->tenant_id, $request->owner_email, 'owner', null);
        $this->finish($request, 'created');
    }

    /**
     * queue の仕事が打ち切られた・落ちた（ProvisionShop::failed）。作っている途中なら、この依頼が作り始めた店を片付けて失敗にする
     */
    public function abandon(string $requestId, Throwable $reason): void
    {
        $request = ShopRequest::query()->find($requestId);

        if ($request === null || $request->status !== 'creating') {
            return;
        }

        report($reason);
        $tenant = Tenant::query()->find($request->tenant_id);
        $cleaned = true;

        // この依頼が作り始めた後にできた店だけを片付ける（前からある店を消さない）
        if ($tenant instanceof Tenant && $request->started_at !== null && CarbonImmutable::parse($tenant->created_at)->gte($request->started_at)) {
            $cleaned = ShopCreator::cleanUp($tenant);
        }

        $this->finish($request, 'failed', $cleaned ? '店を作る途中で止まりました（作りかけは片付けました）' : '店を作る途中で止まり、作りかけを片付けられませんでした（運営が確認します）');
    }

    private function finish(ShopRequest $request, string $status, ?string $failure = null): void
    {
        $request->forceFill(['status' => $status, 'failure' => $failure, 'finished_at' => CarbonImmutable::now()])->save();
        $this->audit->record($status === 'created' ? 'shop.provisioned' : 'shop.provision_failed', null, ['request' => $request->id], tenantId: $status === 'created' ? $request->tenant_id : null);
    }
}
