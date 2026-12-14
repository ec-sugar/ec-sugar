<?php

declare(strict_types=1);

namespace App\Admin\Services;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 店（テナント）とその DB を作る（ADR 0031 SaaS の区切り 3・ADR 0117）。
 * 使うのは CLI（`shop:create`。インストーラー）と queue の仕事（`ProvisionShop`。管理画面や申し込みの依頼）だけ。
 * Web の要求の中では呼ばない（Web は依頼を置くだけ。ADR 0117）。
 *
 * 確かめ（ID・名前・ホスト・複数の店の形の名前）は、どちらの入口でも同じ決まりにするためにここに 1 つ置く
 */
final class ShopCreator
{
    /** 店の住所に使わせない名前（管理画面や将来の役目の名前と紛れる） */
    public const array RESERVED = ['admin', 'api', 'app', 'assets', 'cdn', 'internal', 'mail', 'root', 'smtp', 'static', 'staging', 'status', 'system', 'www'];

    /**
     * 複数の店の形で、店のホストの 1 段目に使わせない名前（店の ID の RESERVED に加えて、同じドメインに置かれやすいほかのサイト・メール・
     * DNS・ホスティングの管理の名前と、自動で探される名前〔mta-sts・wpad・autoconfig など〕。ec-sugar.jp では dev と www が別のサーバーにある。
     * ec-sugar-tls-probe はインストーラーが証明書のワイルドカードを確かめる名前）
     */
    public const array RESERVED_LABELS = [
        ...self::RESERVED,
        'autoconfig', 'autodiscover', 'blog', 'cpanel', 'cpcalendars', 'cpcontacts', 'dev', 'docs', 'ec-sugar-tls-probe', 'ftp', 'imap', 'isatap',
        'localhost', 'mta-sts', 'mx', 'ns', 'ns1', 'ns2', 'ns3', 'ns4', 'plesk', 'pop', 'pop3', 'webdisk', 'webmail', 'whm', 'wpad',
    ];

    /**
     * 申し込み（ADR 0118）で、店のアドレスの 1 段目に使わせない名前（RESERVED_LABELS に加えて）。運営・公式・支払い・ログインを装える名前と、
     * 見本や試しに見える名前。運営が管理画面や CLI から作る時は使える（official・shop・demo-… は運営の店）
     */
    public const array RESERVED_FOR_SIGNUP = [
        'about', 'account', 'accounts', 'auth', 'billing', 'checkout', 'contact', 'demo', 'ec-sugar', 'ecsugar', 'example', 'help', 'info', 'login', 'news',
        'official', 'pay', 'payment', 'payments', 'sample', 'secure', 'security', 'shop', 'signup', 'store', 'stripe', 'sugar', 'support', 'test',
    ];

    /** 申し込みで、店のアドレスのどこにあっても断る語（ハイフンを除いた形で見る。運営・公式・支払いを装える） */
    public const array SIGNUP_FORBIDDEN_PARTS = ['ecsugar', 'official', 'stripe'];

    public function __construct(private readonly AuditLog $audit) {}

    /**
     * 店の ID。店の DB とロールの名前（ec_t_<ID>）になるので、PostgreSQL の識別子に使える字だけ: 英小文字と数字（ハイフンは使えない。
     * 2026-12-04 まではハイフンを通していて、ハイフン入りの ID は DB を作る所で必ず落ちていた）
     */
    public static function idProblem(string $id): ?string
    {
        return preg_match('/\A[a-z0-9]{2,32}\z/', $id) !== 1 || in_array($id, self::RESERVED, true)
            ? '店の ID は英小文字・数字の 2〜32 文字にしてください（ハイフンなどの記号は使えません。admin・www なども使えません）'
            : null;
    }

    public static function nameProblem(string $name): ?string
    {
        return $name === '' || mb_strlen($name) > ShopNames::MAX || preg_match('/\p{C}/u', $name) !== 0
            ? '1〜'.ShopNames::MAX.' 文字の店の名前を指定してください（制御文字は使えません。名前は後から管理画面の「設定 › 基本」で変えられます）'
            : null;
    }

    public static function isShopHost(string $domain): bool
    {
        // ラベルは英小文字・数字・ハイフン、最後のラベルは英字で始まる（IP の住所を弾く）、2 つ以上のラベル
        return strlen($domain) <= 253
            && preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $domain) === 1
            && ! in_array($domain, (array) config('tenancy.central_domains'), true)
            && $domain !== config('admin.domain');
    }

    /**
     * 複数の店の形で、新しい店のホストが入口の受ける名前（ショップのドメインの直下の 1 段）で、紛れる名前でないか。
     * 1 店舗の形（と開発。ショップのドメインが無い）では何も見ない。断る理由を返す（よければ null）
     */
    public static function multiShopHostProblem(string $id, string $domain): ?string
    {
        $parent = config('tls.shop_domain');

        if (config('tls.shops') !== 'multi' || ! is_string($parent) || $parent === '') {
            return null;
        }

        $suffix = '.'.$parent;
        $label = str_ends_with($domain, $suffix) ? substr($domain, 0, -strlen($suffix)) : '';

        // 1 段だけ（点を含まない）。英小文字・数字・ハイフン、先頭と末尾は英数字
        if (preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $label) !== 1) {
            return "複数の店の形では、店のホスト名はショップのドメイン {$parent} の直下の 1 段だけにしてください（例 {$id}.{$parent}）";
        }

        // 3〜4 文字目の -- は国際化ドメイン（xn--）などに取ってある形（RFC 5891）。見た目の似た名前で店を装わせない
        if (substr($label, 2, 2) === '--') {
            return "{$label} は使えません（3〜4 文字目に -- を含む名前は、国際化ドメインなどの形と紛れる）";
        }

        if (in_array($label, self::RESERVED_LABELS, true)) {
            return "{$label}.{$parent} は使えません（管理画面・中央のホスト・同じドメインのほかのサイトやメールの名前と紛れる）";
        }

        return null;
    }

    /**
     * 申し込みで選んだ店のアドレスの 1 段目から店の ID を作る（ハイフンを除く。my-shop と myshop は同じ ID になり、
     * 見た目の似たアドレスの店を 2 つ作らせない）
     */
    public static function signupId(string $label): string
    {
        return str_replace('-', '', $label);
    }

    /**
     * 申し込みで選んだ店のアドレスの 1 段目。運営の入口より狭い: 3 文字以上・装える名前を使わせない・運営の店の名前の形（demo…）を使わせない
     */
    public static function signupLabelProblem(string $label): ?string
    {
        if (strlen($label) < 3) {
            return 'ショップのアドレスは 3 文字以上にしてください';
        }

        // ハイフンを除いた形でも比べる（o-fficial・my-ec-sugar・d-ev のように、ハイフンの入れ方で決まりを越えさせない）
        $plain = self::signupId($label);
        $reserved = array_map(self::signupId(...), [...self::RESERVED_LABELS, ...self::RESERVED_FOR_SIGNUP]);
        $taken = in_array($plain, $reserved, true) || str_starts_with($plain, 'demo');

        foreach (self::SIGNUP_FORBIDDEN_PARTS as $part) {
            $taken = $taken || str_contains($plain, $part);
        }

        return $taken ? "{$label} は使えません（ほかの名前をお選びください）" : null;
    }

    /**
     * 新しい店を作れるか（ID・名前・ホスト・もうある店・使われているホスト・複数の店の形の名前）。断る理由を返す（よければ null）
     */
    public static function problemForNew(string $id, string $name, string $domain): ?string
    {
        $problem = self::idProblem($id) ?? self::nameProblem($name);

        if ($problem !== null) {
            return $problem;
        }

        if (! self::isShopHost($domain)) {
            return '店のホスト名を英小文字で指定してください（例 demo.shop.example.com。管理画面のホストや IP の住所は使えません）';
        }

        if (Tenant::query()->whereKey($id)->exists()) {
            return "店の ID {$id} はもう使われています";
        }

        if (DB::table('domains')->where('domain', $domain)->exists()) {
            return "ホスト名 {$domain} はほかの店が使っています";
        }

        return self::multiShopHostProblem($id, $domain);
    }

    /**
     * 店を作る（行を足すと、店の DB とロールの作成・移行・初期の値が同期で走る。TenancyServiceProvider）。
     * 途中で落ちたら、この流れが作った店の行と DB を片付けてから ShopCreationFailed を投げる（ほかの流れが作った店には触らない）
     *
     * @param  string  $by  監査ログに残す作った人（cli:… ・operator:… ・申し込みの依頼の ID）
     */
    public function create(string $id, string $name, string $domain, string $by): Tenant
    {
        $tenant = new Tenant(['id' => $id, 'name' => $name]);

        try {
            $tenant->save();
            $tenant->domains()->create(['domain' => $domain]);
        } catch (Throwable $e) {
            // 店の DB の移行・初期の値の途中で落ちると、店の文脈に入ったままになることがある。中央へ戻ってから片付ける
            if (tenancy()->initialized) {
                tenancy()->end();
            }

            // 行を足す前に落ちた（同じ ID を先に作られたなど）ときは、この流れの物は何も無い。他人の店を消さない
            throw new ShopCreationFailed($e, $tenant->exists ? self::cleanUp($tenant) : null);
        }

        $this->audit->record('tenant.created', null, ['by' => $by, 'domain' => $domain], $id);

        return $tenant;
    }

    /**
     * 作りかけの店を片付ける（消すと店の DB とロールも消える。TenancyServiceProvider の TenantDeleted）。片付けられたか
     */
    public static function cleanUp(Tenant $tenant): bool
    {
        try {
            $tenant->delete();

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
