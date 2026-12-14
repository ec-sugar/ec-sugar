<?php

declare(strict_types=1);

namespace App\Admin\Console;

use App\Admin\Services\ShopCreationFailed;
use App\Admin\Services\ShopCreator;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 店（テナント）を作る（ADR 0031）。インストーラーが最初の店を作るのに使う。
 *
 *   php artisan shop:create demo --name="はじめての店" --domain=demo.shop.example.com
 *
 * 店の DB とロールを作る力は CLI（サーバーの root）だけが持つ。管理画面（Web のプロセス）からは作らない。
 * 同じ内容で流し直しても何も変えない（インストーラーの冪等のため）。名前だけが違うときも通す（名前は後から管理画面で変えられる）。ホスト名の違う同じ店・ほかの店のホスト名は断る。
 * DB の用意の途中で落ちたら、この流れが作った店の行と DB を片付ける（ほかの流れが作った店には触らない）。
 *
 * 複数の店の形（config の tls.shops が multi で、ショップのドメインがある。ADR 0090）で新しく作る店のホストは、
 * ショップのドメインの直下の 1 段だけ（入口の nginx・Caddy・cloudflared が受けるのは *.<ショップのドメイン> だけなので、ほかの名前の店は開けない）。
 * 1 段目は店の ID と違ってよい（ID demosake・ホスト demo-sake.ec-sugar.jp。店の DB の名前にハイフンを使わないため）。
 * 管理画面・中央のホスト（api）・同じドメインのほかのサーバーのサイトやメールの名前（www・dev・mail など）と紛れる名前は断る。
 * もうある店を同じ内容で流し直すとき（1 店舗の形から広げたサーバーのインストーラー）は、この決まりを当てない
 */
final class ShopCreateCommand extends Command
{
    protected $signature = 'shop:create
        {id : 店の ID（英小文字・数字・ハイフン、2〜32 文字。店の DB の名前にも使う）}
        {--name= : 店の名前（1〜100 文字。後から管理画面で変えられる）}
        {--domain= : 店のホスト名（例 demo.shop.example.com。複数の店の形ではショップのドメインの直下の 1 段）}';

    protected $description = '店（テナント）とその DB を作る';

    public function handle(ShopCreator $creator): int
    {
        $id = (string) $this->argument('id');
        $name = trim((string) $this->option('name'));
        $domain = (string) $this->option('domain');

        if (($problem = ShopCreator::idProblem($id)) !== null) {
            $this->error($problem);

            return self::INVALID;
        }

        if (($problem = ShopCreator::nameProblem($name)) !== null) {
            $this->error('--name に '.$problem);

            return self::INVALID;
        }

        if (! ShopCreator::isShopHost($domain)) {
            $this->error('--domain に店のホスト名を英小文字で指定してください（例 demo.shop.example.com。管理画面のホストや IP の住所は使えません）');

            return self::INVALID;
        }

        $existing = Tenant::query()->find($id);

        if ($existing instanceof Tenant) {
            // 名前は後から管理画面で変えられるので、ホスト名が同じなら名前が違っても同じ店として通す（インストーラーの流し直しを止めない）。名前は書き戻さない
            if ($existing->domains()->pluck('domain')->all() === [$domain]) {
                $this->info($existing->name === $name
                    ? "店 {$id} はもうあります（何も変えていません）"
                    : "店 {$id} はもうあります（何も変えていません。名前は管理画面で変えた「{$existing->name}」のままです）");

                return self::SUCCESS;
            }

            $this->error("店 {$id} はもう別の内容であります（ホスト名が違う）。別の ID にするか、管理画面で今の店を確認してください");

            return self::FAILURE;
        }

        if (DB::table('domains')->where('domain', $domain)->exists()) {
            $this->error("ホスト名 {$domain} はほかの店が使っています");

            return self::FAILURE;
        }

        $problem = ShopCreator::multiShopHostProblem($id, $domain);

        if ($problem !== null) {
            $this->error($problem);

            return self::INVALID;
        }

        try {
            $creator->create($id, $name, $domain, 'cli:'.(get_current_user() ?: 'unknown'));
        } catch (ShopCreationFailed $e) {
            report($e->getPrevious() ?? $e);
            $this->error("店 {$id} を作れませんでした: ".($e->getPrevious() ?? $e)::class);

            if ($e->cleaned === true) {
                $this->warn("作りかけの店 {$id} を片付けました。原因を解消して再実行してください");
            } elseif ($e->cleaned === false) {
                $this->error("作りかけの店 {$id} を片付けられませんでした。中央 DB の tenants の行と、店の DB・ロールを手動で確認してください");
            }

            return self::FAILURE;
        }

        $this->info("店 {$id}（{$name}）を作りました: https://{$domain}/");
        // 新しい店のショップは準備中
        $this->line('ショップは準備中です。管理画面の「設定 › 基本」で、準備中に入るパスワードを決めるか、公開にしてください。');

        return self::SUCCESS;
    }
}
