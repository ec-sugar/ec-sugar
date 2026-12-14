{{--
    ご注文の確認。核の既定の画面（ADR 0028 の 4）。テーマが order-lookup の画面を持てばそちらで描く。
    $orderNumber（入れ直しのための注文番号）、$flash（error）。照会は route('storefront.orders.find') へ POST（@csrf、order_number・email）
--}}
@extends($theme->view('layout'))

@section('title', 'ご注文の確認 — '.$shop->name)

@section('content')
    <div class="sugar-purchase sugar-purchase--form" data-test="order-lookup">
        <h1 class="sugar-purchase__title">ご注文の確認</h1>
        <p class="sugar-purchase__text">ご注文番号と、ご注文時のメールアドレスを入力してください。ご注文番号は、ご注文確認メールに記載しています。</p>
        @if ($flash['error'])
            <p role="alert" class="sugar-purchase__notice sugar-purchase__notice--alert" data-test="order-lookup-error">{{ $flash['error'] }}</p>
        @endif
        <form method="post" action="{{ route('storefront.orders.find') }}" class="sugar-lookup__form" novalidate>
            @csrf
            <label class="sugar-field">
                <span class="sugar-field__label sugar-field__label--strong">ご注文番号</span>
                <input type="text" name="order_number" value="{{ $orderNumber }}" maxlength="64" autocomplete="off" spellcheck="false" required class="sugar-field__input" data-test="lookup-order-number">
            </label>
            <label class="sugar-field">
                <span class="sugar-field__label sugar-field__label--strong">メールアドレス</span>
                <input type="email" name="email" maxlength="254" autocomplete="email" required class="sugar-field__input" data-test="lookup-email">
            </label>
            <button type="submit" class="sugar-purchase__button sugar-purchase__button--submit" data-test="lookup-submit">ご注文を確認する</button>
        </form>
    </div>
@endsection
