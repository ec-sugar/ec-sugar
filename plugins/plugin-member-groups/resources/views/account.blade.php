{{--
    マイページの「法人・卸」（App「会員グループ」。会員だけ）。JavaScript を使わないフォーム。
    $state（form = お申し込みの欄・pending = 審査中の内容・active = ご利用中）・$application（審査中のお申し込みの欄〔company・department・phone・purpose・at〕か null）・
    $declined（前のお申し込みをお断りした後か）・$old（誤りで戻った時の値）・$limits（欄の長さの上限）。
    グループの名前は出さない（入れるグループはお店が決める）
--}}
@extends($theme->view('layout'))

@section('title', '法人・卸のお申し込み — '.$shop->name)

@section('content')
    <div class="sugar-page sugar-account" data-test="member-groups-account">
        <h1 class="sugar-page__title">法人・卸のお申し込み</h1>
        @if ($flash['message'])
            <p role="status" class="sugar-page__note" data-test="member-groups-message">{{ $flash['message'] }}</p>
        @endif
        @if ($flash['error'])
            <p role="alert" class="sugar-account__error" data-test="member-groups-error">{{ $flash['error'] }}</p>
        @endif

        @if ($state === 'active')
            <div class="sugar-account__section" data-test="member-groups-active">
                <p class="sugar-page__lead">お申し込み済みで、ご利用いただけます。ログインしてご覧いただくと、法人・卸のお客さま向けの価格でご注文いただけます。</p>
            </div>
        @elseif ($state === 'pending')
            <div class="sugar-account__section" data-test="member-groups-pending">
                <p class="sugar-page__lead">お申し込みは審査中です。お店で確認した後、結果をメールでお知らせします。</p>
                <span class="sugar-account__status" data-test="member-groups-status">審査中</span>
                <ul class="sugar-account__lines">
                    <li>会社名・屋号: {{ $application['company'] }}</li>
                    @if ($application['department'] !== null)
                        <li>部署: {{ $application['department'] }}</li>
                    @endif
                    @if ($application['phone'] !== null)
                        <li>電話番号: {{ $application['phone'] }}</li>
                    @endif
                    @if ($application['purpose'] !== null)
                        <li>ご利用の目的: {{ $application['purpose'] }}</li>
                    @endif
                    <li>お申し込みの日時: {{ $application['at'] }}</li>
                </ul>
            </div>
        @else
            <p class="sugar-page__lead">法人・卸のお客さま向けの価格でのご購入をご希望の方は、こちらからお申し込みください。お店で確認した後、結果をメールでお知らせします。お名前とメールアドレスは、会員登録の内容を使います。</p>
            @if ($declined)
                <p class="sugar-account__notice" data-test="member-groups-declined">前回のお申し込みは、お受けできませんでした。内容を見直して、もう一度お申し込みいただけます。</p>
            @endif
            @if ($errors->any())
                <p role="alert" class="sugar-account__error" data-test="member-groups-invalid">{{ $errors->first() }}</p>
            @endif

            <form method="post" action="/p/member-groups/account" class="sugar-account__section sugar-account__form">
                @csrf
                <div class="sugar-account__field">
                    <label class="sugar-account__label" for="member-groups-company">会社名・屋号</label>
                    <input id="member-groups-company" type="text" name="company" value="{{ $old['company'] }}" maxlength="{{ $limits['company'] }}" autocomplete="organization" required class="sugar-account__input" data-test="member-groups-company">
                </div>
                <div class="sugar-account__field">
                    <label class="sugar-account__label" for="member-groups-department">部署（任意）</label>
                    <input id="member-groups-department" type="text" name="department" value="{{ $old['department'] }}" maxlength="{{ $limits['department'] }}" class="sugar-account__input" data-test="member-groups-department">
                </div>
                <div class="sugar-account__field">
                    <label class="sugar-account__label" for="member-groups-phone">電話番号（任意）</label>
                    <input id="member-groups-phone" type="tel" name="phone" value="{{ $old['phone'] }}" maxlength="20" autocomplete="tel" class="sugar-account__input" data-test="member-groups-phone">
                </div>
                <div class="sugar-account__field">
                    <label class="sugar-account__label" for="member-groups-purpose">ご利用の目的（任意）</label>
                    <textarea id="member-groups-purpose" name="purpose" rows="5" maxlength="{{ $limits['purpose'] }}" class="sugar-account__input" data-test="member-groups-purpose">{{ $old['purpose'] }}</textarea>
                    <p class="sugar-page__note">{{ number_format($limits['purpose']) }} 文字まで。</p>
                </div>
                <button type="submit" class="sugar-account__primary" data-test="member-groups-submit">申し込む</button>
            </form>
        @endif
        <p class="sugar-account__foot"><a href="/account">マイページに戻る</a></p>
    </div>
@endsection
