<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| 運営の管理画面（ADR 0013）
|--------------------------------------------------------------------------
| 管理画面は店頭・中央とは別のホスト名で受ける（CONCEPT 7.2）。ログインはパスキーだけ。
| このホストはテナントとして解決しない（config/tenancy.php の central_domains に自動で入る）。
*/

return [
    // 管理画面のホスト名と、ブラウザから見えるオリジン（パスキーはこのオリジンでしか使えない）
    'domain' => env('ADMIN_DOMAIN', 'admin.localhost'),
    'url' => rtrim((string) env('ADMIN_URL', 'http://admin.localhost:8080'), '/'),

    // 入口の形（ADR 0119）。restricted（既定）は管理画面のホストごと allowed_ips の中からだけ。open はホストを誰でも開け
    // （店の人のログイン・招待・ショップの申し込み）、運営のアカウントだけ allowed_ips の中からしか使えない
    'entrance' => (string) env('ADMIN_ENTRANCE', 'restricted'),

    // 接続元の制限（カンマ区切りの IP / CIDR）。空なら制限しない。本番では必ず設定する
    'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('ADMIN_ALLOWED_IPS', ''))))),

    // セッション。店頭とは別の Cookie 名で、他サイトからの遷移には送らない（SameSite=Strict）
    'session_cookie' => env('ADMIN_SESSION_COOKIE', 'sugar_admin_session'),
    'session_idle_minutes' => (int) env('ADMIN_SESSION_IDLE_MINUTES', 30),
    'session_max_hours' => (int) env('ADMIN_SESSION_MAX_HOURS', 12),

    // 重要な操作（パスキーの追加・削除など）の前に求める再確認の有効時間
    'confirm_seconds' => (int) env('ADMIN_CONFIRM_SECONDS', 300),

    // CLI が発行する登録トークンの有効時間
    'enrollment_minutes' => (int) env('ADMIN_ENROLLMENT_MINUTES', 30),
    // まだ誰もパスキーを持っていない最初の登録だけは長く（入れた直後に DNS の反映を待てるように。ADR 0031）
    'first_enrollment_minutes' => (int) env('ADMIN_FIRST_ENROLLMENT_MINUTES', 1440),
    // 店の人の招待のリンクの有効時間（ADR 0116。受ける人がメールを見るまでの余裕）
    'invitation_hours' => (int) env('ADMIN_INVITATION_HOURS', 72),
    // 店を作る依頼の上限（ADR 0117）。1 日（24 時間）の依頼の数と、全部の店の数（作る途中の依頼を含む）。
    // 店ごとに DB とロールを作るので、置き場と DB の数を守る（ホストするなら上限は要る）
    'shop_requests_per_day' => (int) env('ADMIN_SHOP_REQUESTS_PER_DAY', 20),
    'max_shops' => (int) env('ADMIN_MAX_SHOPS', 200),

    // 店の申し込み（SaaS の区切り 4、ADR 0118）。誰でもメールアドレスを確かめて店を作れる入口（管理画面のホストの /signup）。
    // 既定は無効。有効にしても、働くのは複数の店の形（ADR 0090）だけ。店を作るのは queue の仕事で、全部の店の数の上限（max_shops）は上と共通
    'signup' => [
        'enabled' => (bool) env('ADMIN_SIGNUP', false),
        // 申し込みから置ける店を作る依頼の 1 日（24 時間）の数。管理画面からの依頼（shop_requests_per_day）とは別に数える
        'shops_per_day' => (int) env('ADMIN_SIGNUP_SHOPS_PER_DAY', 20),
        // 店の数の上限（max_shops）のうち、申し込みに使わせない余白（運営が管理画面から作る分を残す）
        'keep_free' => (int) env('ADMIN_SIGNUP_KEEP_FREE', 20),
        // 申し込みで送るメール（確認コード）の 1 日の数（全体。メールを送らせる道具にさせない）
        'mails_per_day' => (int) env('ADMIN_SIGNUP_MAILS_PER_DAY', 200),
        // 利用規約の URL（https）。入れると、申し込みの画面に示して同意を求め、同意の時と URL を残す
        'terms_url' => env('ADMIN_SIGNUP_TERMS_URL'),
        // ボットの確かめ（Cloudflare Turnstile）。両方入れた時だけ働く。広く開けるなら入れる
        'turnstile' => [
            'site_key' => env('ADMIN_SIGNUP_TURNSTILE_SITE_KEY'),
            'secret' => env('ADMIN_SIGNUP_TURNSTILE_SECRET'),
        ],
    ],

    // おかしな動きを数えるか（ADR 0103）。いつも数える。環境変数では切れない（盗んだ人に .env 1 行で黙らせない）。
    // 切るのはテストだけ（監査ログは追記だけでテストの間で消えないので、ほかのテストの記録を数えて知らせのメールの中身が揺れる。tests/TestCase.php）
    'detect_anomalies' => true,
];
