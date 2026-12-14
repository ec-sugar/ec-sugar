{{--
    特定商取引法に基づく表記。核の既定の画面（ADR 0028 の 4）。テーマが legal の画面を持てばそちらで描く。
    $shop->legal（list<{label, value}>。未設定なら空）。表記のまとまりはページの中央に置き、中の文字は左寄せ
--}}
@extends($theme->view('layout'))

@section('title', '特定商取引法に基づく表記 — '.$shop->name)

@section('content')
    <div class="sugar-purchase sugar-purchase--legal">
        <h1 class="sugar-purchase__title">特定商取引法に基づく表記</h1>

        @if ($shop->legal === [])
            <p class="sugar-legal__empty" data-test="legal-empty">ただいま準備中です。お問い合わせはお店までお願いします。</p>
        @else
            <dl class="sugar-legal__list">
                @foreach ($shop->legal as $row)
                    <div class="sugar-legal__row">
                        <dt>{{ $row['label'] }}</dt>
                        <dd>{{ $row['value'] }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </div>
@endsection
