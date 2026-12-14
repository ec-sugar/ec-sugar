<?php

declare(strict_types=1);

namespace App\Admin\Services;

use App\Admin\Mail\ShopSignupMail;
use App\Admin\Models\Operator;
use App\Admin\Models\ShopRequest;
use App\Admin\Models\ShopSignup;
use App\Core\RateLimit\Throttle;
use App\Models\Tenant;
use App\Storefront\Access\ClientSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * 店の申し込み（SaaS の区切り 4、ADR 0118）。誰でも: メールアドレス → メールのコード → 店の名前とアドレス → 店を作る依頼（ADR 0117）。
 *
 * - 使うのは、設置した人が有効にした（ADMIN_SIGNUP）複数の店の形のサーバーだけ。既定は無効
 * - **コードを確かめる前は何も作らない**（置くのは申し込みの行だけ）。店を作る依頼を置けるのは、コードを確かめた申し込み 1 つにつき 1 つ
 * - 始める: いつも同じ答え（申し込みの ID とブラウザの印）。そのアドレスでもう店を作っていても、回数を越えても変えない。
 *   調べて送るのは応答の後。もう店があるアドレスには、コードの代わりに「もうあります」の知らせを送る（始めた人には分からない）
 * - 回数: 接続元 × メールで 1 時間 3 通・接続元で 1 時間 10 通・メールで 1 日 5 通・全体で 1 日の上限（メールを送らせる道具にさせない）
 * - コードは 6 桁・15 分・5 回まで。行の ID と合わせた HMAC だけを残す。始めたブラウザの印（SHA-256 だけを残す）が無いと確かめにも進めない
 *   （メールを盗み見ただけの人・申し込みの ID を知っただけの人は進めない。印が違う時は回数を数えない: 他人が本人を締め出せない）
 * - 確かめた後、30 分のうちに店の名前とアドレスを決める。決まり・上限・1 つのメールで 1 店は ShopProvisioning::place が錠の中で見る
 */
final class ShopSignups
{
    public const int CODE_MINUTES = 15;

    /** コードを確かめてから、店の名前とアドレスを決めるまで */
    public const int CHOOSE_MINUTES = 30;

    public const int MAX_ATTEMPTS = 5;

    public const int PAIR_HOURLY_LIMIT = 3;

    public const int SOURCE_HOURLY_LIMIT = 10;

    public const int EMAIL_DAILY_LIMIT = 5;

    /** 1 つの接続元から始められる 1 日の回数（1 つの接続元に、全体の 1 日のメールの上限を使い切らせない） */
    public const int SOURCE_DAILY_LIMIT = 20;

    /** 申し込んだブラウザが、できあがりを聞ける時間 */
    public const int STATUS_HOURS = 24;

    private const string ALL_KEY = 'shop-signup|all';

    public function __construct(
        private readonly ShopProvisioning $provisioning,
        private readonly AuditLog $audit,
    ) {}

    /**
     * 申し込みを受け付けているか（設置した人が有効にした、複数の店の形のサーバーだけ）
     */
    public static function enabled(): bool
    {
        $parent = config('tls.shop_domain');

        return config('admin.signup.enabled') === true && config('tls.shops') === 'multi' && is_string($parent) && $parent !== '';
    }

    /**
     * 規約の URL（https だけ。設定が無い・形が違えば示さない）
     */
    public static function termsUrl(): ?string
    {
        $url = config('admin.signup.terms_url');

        return is_string($url) && strlen($url) <= 300 && preg_match('#\Ahttps://[a-z0-9.-]+(?:/[\w\-./%~]*)?\z#i', $url) === 1 ? $url : null;
    }

    /**
     * 始める。答えはいつも同じ形（申し込みの ID とブラウザの印）。回数を越えた時は、行を作らずに使えない ID と印を返す
     *
     * @return array{signup: string, token: string}
     */
    public function start(string $email, ?string $ip): array
    {
        $email = Operator::normalizeEmail($email);
        $index = Operator::emailIndex($email);
        $source = ClientSource::of($ip);
        $token = bin2hex(random_bytes(32));
        // 回数は、数える時だけの正規化をしたアドレスで数える（+ より後ろや Gmail のドットを変えて上限を越えさせない）
        $count = ShopProvisioning::countIndex($email);
        $keys = [
            ['shop-signup|pair|'.hash('sha256', $source.'|'.$count), self::PAIR_HOURLY_LIMIT, 3600],
            ['shop-signup|source|'.$source, self::SOURCE_HOURLY_LIMIT, 3600],
            ['shop-signup|source-day|'.$source, self::SOURCE_DAILY_LIMIT, 86_400],
            ['shop-signup|email|'.$count, self::EMAIL_DAILY_LIMIT, 86_400],
            [self::ALL_KEY, max(1, (int) config('admin.signup.mails_per_day')), 86_400],
        ];

        // 先に数えてから比べる（狭い上限から）
        $over = Throttle::firstOver($keys);

        if ($over !== null) {
            // 全体の上限に達したことは、運営が気づけるように 1 日に 1 回だけ記録する（達している間、ほかの人の申し込みも止まる）
            if ($over === self::ALL_KEY && Throttle::allow('shop-signup|all-noted', 1, 86_400)) {
                $this->audit->record('signup.mail_cap_reached', null, ['per_day' => (int) config('admin.signup.mails_per_day')], ip: $ip);
            }

            return ['signup' => strtolower((new ShopSignup)->newUniqueId()), 'token' => $token];
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $signup = new ShopSignup(['email' => $email, 'email_index' => $index, 'code_hash' => '', 'browser_hash' => hash('sha256', $token), 'expires_at' => CarbonImmutable::now()->addMinutes(self::CODE_MINUTES)]);
        $signup->id = strtolower($signup->newUniqueId());
        $signup->code_hash = self::codeHash($signup->id, $code);
        $signup->save();

        // そのアドレスにもう店があるかで、答えの時間を変えない（調べて送るのは応答の後）
        \Illuminate\Support\defer(fn () => $this->send($signup, $email, $code, $ip));

        return ['signup' => $signup->id, 'token' => $token];
    }

    private function send(ShopSignup $signup, string $email, string $code, ?string $ip): void
    {
        if ($this->provisioning->hasSignupShop(ShopProvisioning::countIndex($email))) {
            // この申し込みは進めない（コードは送らない）。本人には、もう店があることとログインの入口を知らせる。
            // 期限は動かさず、コードを誰も知らない値に替える（始めたブラウザから見える様子を、店が無いアドレスの時と同じにする）
            $signup->forceFill(['code_hash' => bin2hex(random_bytes(32))])->save();
            Mail::to($email)->queue(new ShopSignupMail(ShopSignupMail::ALREADY, null, (string) config('admin.url')));

            return;
        }

        $this->audit->record('signup.started', null, ['signup' => $signup->id], ip: $ip);
        Mail::to($email)->queue(new ShopSignupMail(ShopSignupMail::CODE, $code, (string) config('admin.url')));
    }

    /**
     * メールのコードを確かめる。合えば、店の名前とアドレスを決める段へ（30 分）
     */
    public function verify(string $id, string $token, string $code, ?string $ip): bool
    {
        if (preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            return false;
        }

        $verified = DB::connection((new ShopSignup)->getConnectionName())->transaction(function () use ($id, $token, $code): ?bool {
            $signup = $this->locked($id, $token);

            if ($signup === null || $signup->shop_request_id !== null || $signup->expires_at->isPast() || $signup->attempts >= self::MAX_ATTEMPTS) {
                return null;
            }

            if (! hash_equals($signup->code_hash, self::codeHash($signup->id, $code))) {
                $signup->forceFill(['attempts' => $signup->attempts + 1])->save();

                return null;
            }

            if ($signup->verified_at !== null) {
                return false;
            }

            $now = CarbonImmutable::now();
            $signup->forceFill(['verified_at' => $now, 'expires_at' => $now->addMinutes(self::CHOOSE_MINUTES)])->save();

            return true;
        });

        // true は今確かめた（記録する）、false は前に確かめてある
        if ($verified === true) {
            $this->audit->record('signup.verified', null, ['signup' => $id], ip: $ip);
        }

        return $verified !== null;
    }

    /**
     * 店の名前とアドレスを決めて、店を作る依頼を置く（作るのは queue の仕事。ADR 0117）。断る理由は AccessRuleException（見せてよい文）
     */
    public function createShop(string $id, string $token, string $name, string $label, bool $acceptedTerms, ?string $ip): ShopRequest
    {
        $label = strtolower(trim($label));

        if (preg_match('/\A[a-z0-9][a-z0-9-]{1,30}[a-z0-9]\z/', $label) !== 1) {
            throw new AccessRuleException('ショップのアドレスは、英小文字・数字・ハイフンの 3〜32 文字にしてください（先頭と末尾は英小文字か数字）');
        }

        $terms = self::termsUrl();

        if ($terms !== null && ! $acceptedTerms) {
            throw new AccessRuleException('利用規約をお読みのうえ、同意にチェックを入れてください');
        }

        $domain = $label.'.'.config('tls.shop_domain');
        // 店の ID は DB の名前になるので、アドレスからハイフンを除いたもの
        $shopId = ShopCreator::signupId($label);

        $request = DB::connection((new ShopSignup)->getConnectionName())->transaction(function () use ($id, $token, $name, $shopId, $domain, $terms): ShopRequest {
            $signup = $this->locked($id, $token);

            if ($signup === null || $signup->verified_at === null || $signup->expires_at->isPast()) {
                throw new AccessRuleException('申し込みの期限が切れました。お手数ですが、最初からやり直してください');
            }

            // 作れなかった依頼の後は、期限のうちなら選び直せる
            if ($signup->shop_request_id !== null && ShopRequest::query()->whereKey($signup->shop_request_id)->value('status') !== 'failed') {
                throw new AccessRuleException('この申し込みは、もう受け付けています');
            }

            if (ShopCreator::idProblem($shopId) !== null) {
                throw new AccessRuleException('このアドレスは使えません。ほかの名前をお選びください');
            }

            if (Tenant::query()->whereKey($shopId)->exists() || DB::connection((new Tenant)->getConnectionName())->table('domains')->where('domain', $domain)->exists()) {
                throw new AccessRuleException('このアドレスはもう使われています。ほかの名前をお選びください');
            }

            $request = $this->provisioning->place($shopId, $name, $domain, $signup->email, null, ShopProvisioning::SOURCE_SIGNUP);
            // 同意の記録は最初のものを残す（作れなかった後の選び直しで上書きしない）
            $signup->forceFill(['shop_request_id' => $request->id] + ($signup->terms_accepted_at === null && $terms !== null ? ['terms_accepted_at' => CarbonImmutable::now(), 'terms_url' => $terms] : []))->save();

            return $request;
        });

        // 行が確定してから、記録と queue の仕事
        $this->provisioning->announce($request, null, $ip);

        return $request;
    }

    /**
     * 申し込んだブラウザが、今の様子を聞く（24 時間）。申し込みが無い・印が違えば null
     *
     * @return array{step: 'code'|'shop'|'queued'|'creating'|'created'|'failed', domain?: string, failure?: string|null}|null
     */
    public function status(string $id, string $token): ?array
    {
        $signup = $this->find($id, $token);

        if ($signup === null) {
            // 回数を越えた時に渡した、行の無い ID も、コードの期限の間は「コードを待っている」と答える（越えたかどうかを見分けさせない）
            return self::startedWithin($id, self::CODE_MINUTES) ? ['step' => 'code'] : null;
        }

        if ($signup->created_at->lt(CarbonImmutable::now()->subHours(self::STATUS_HOURS))) {
            return null;
        }

        $request = $signup->shop_request_id === null ? null : ShopRequest::query()->find($signup->shop_request_id);

        if ($request === null) {
            return $signup->expires_at->isPast() ? null : ['step' => $signup->verified_at === null ? 'code' : 'shop'];
        }

        return ['step' => $request->status, 'domain' => $request->domain, 'failure' => $request->status === 'failed' ? $request->failure : null];
    }

    private function locked(string $id, string $token): ?ShopSignup
    {
        return $this->find($id, $token, lock: true);
    }

    private function find(string $id, string $token, bool $lock = false): ?ShopSignup
    {
        if (preg_match('/\A[0-9a-hjkmnp-tv-z]{26}\z/', $id) !== 1 || preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            return null;
        }

        $signup = ShopSignup::query()->whereKey($id)->when($lock, static fn ($q) => $q->lockForUpdate())->first();

        return $signup !== null && hash_equals($signup->browser_hash, hash('sha256', $token)) ? $signup : null;
    }

    /**
     * 申し込みの ID（ULID）の時刻が、今から $minutes 分の内か（形の違う ID・先の時刻は偽）
     */
    private static function startedWithin(string $id, int $minutes): bool
    {
        if (preg_match('/\A[0-9a-hjkmnp-tv-z]{26}\z/', $id) !== 1) {
            return false;
        }

        $ms = 0;

        foreach (str_split(substr($id, 0, 10)) as $char) {
            $ms = $ms * 32 + (int) strpos('0123456789abcdefghjkmnpqrstvwxyz', $char);
        }

        $now = (int) (CarbonImmutable::now()->getPreciseTimestamp(3));

        return $ms <= $now && $ms > $now - $minutes * 60_000;
    }

    private static function codeHash(string $id, string $code): string
    {
        return hash_hmac('sha256', $id.'|'.$code, hash_hkdf('sha256', (string) config('app.key'), 32, 'shop-signup-code'));
    }
}
