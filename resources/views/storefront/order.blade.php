{{--
    ご注文の状況。核の既定の画面（ADR 0028 の 4）。テーマが order の画面を持てばそちらで描く。
    $order（OrderView: number()・status・statusLabel・placedAt・items（title・quantity・amountLabel・reduced〔軽減税率の対象。※ を添える〕）・discounts・points〔ADR 0068〕・giftCard〔ADR 0076〕・
    shippingLabel・totalLabel・taxes・shipments（carrier・trackingNumber・shippedAt）・deliveryWish〔ADR 0059〕・fields・fieldsWithheld〔ADR 0066〕・links・payment〔ADR 0058〕・charges〔ADR 0074・0078〕・
    cancelled()）。名前・住所・電話は渡さない
--}}
@extends($theme->view('layout'))

@section('title', 'ご注文 '.$order->number().' — '.$shop->name)

@section('content')
    <div class="sugar-purchase sugar-purchase--form" data-test="order">
        <h1 class="sugar-purchase__title">ご注文の状況</h1>
        <div class="sugar-order__meta">
            <span class="sugar-order__status" data-test="order-status-label">{{ $order->statusLabel }}</span>
            <span class="sugar-purchase__note">ご注文番号 <span class="sugar-purchase__amount" data-test="order-number">{{ $order->number() }}</span>・{{ $order->placedAt }}</span>
        </div>
        @if ($order->cancelled())
            <p class="sugar-purchase__notice sugar-purchase__notice--large" data-test="order-cancelled-note">このご注文は取り消しました。お支払い済みの場合は、返金の手続きをしています。</p>
        @endif
        {{-- お届け日時のご希望（核の部品。選ばなかった注文では何も出さない。ADR 0059） --}}
        <x-storefront::delivery-summary :label="$order->deliveryWish" :preorder="$order->preorder" :ordered-on="$order->preorderOrderedOn" />
        {{-- 注文の項目の答え（核の部品。選ぶ・チェックの答えと、文の答えは「お店に届いています」の一言だけ。ADR 0066） --}}
        <x-storefront::order-fields-summary :fields="$order->fields" :withheld="$order->fieldsWithheld" />
        @if ($order->shipments !== [])
            <section class="sugar-order__section" aria-labelledby="shipments">
                <h2 id="shipments" class="sugar-purchase__heading">発送</h2>
                @foreach ($order->shipments as $shipment)
                    <p class="sugar-order__shipment" data-test="shipment">{{ $shipment['shippedAt'] }} 発送{{ $shipment['carrier'] ? '（'.$shipment['carrier'].'）' : '' }}@if ($shipment['trackingNumber'])　お問い合わせ番号 <span class="sugar-purchase__amount">{{ $shipment['trackingNumber'] }}</span>@endif</p>
                @endforeach
            </section>
        @endif
        <section class="sugar-order__section" aria-labelledby="items">
            <h2 id="items" class="sugar-purchase__heading">ご注文の内容</h2>
            <dl class="sugar-order__lines">
                @foreach ($order->items as $item)
                    <div class="sugar-order__line" data-test="order-item"><dt>{{ $item['title'] }}@if ($item['reduced'] ?? false) ※@endif × {{ $item['quantity'] }}</dt><dd class="sugar-purchase__amount">{{ $item['amountLabel'] }}</dd></div>
                @endforeach
                @foreach ($order->discounts as $discount)
                    <div class="sugar-order__line" data-test="order-discount"><dt>{{ $discount['title'] }}</dt><dd class="sugar-purchase__amount">{{ $discount['amountLabel'] }}</dd></div>
                @endforeach
                @if ($order->shippingLabel)
                    <div class="sugar-order__line"><dt>送料</dt><dd class="sugar-purchase__amount">{{ $order->shippingLabel }}</dd></div>
                @endif
                @foreach ($order->charges as $charge)
                    <div class="sugar-order__line" data-test="order-charge"><dt>{{ $charge['title'] }}</dt><dd class="sugar-purchase__amount">{{ $charge['amountLabel'] }}</dd></div>
                @endforeach
                <div class="sugar-order__line sugar-order__line--total"><dt>お支払いの合計（税込み）</dt><dd class="sugar-purchase__amount" data-test="order-total">{{ $order->totalLabel }}</dd></div>
            </dl>
            {{-- 税率ごとの内訳（核の部品。ADR 0063） --}}
            <x-storefront::tax-breakdown :taxes="$order->taxes" />
            {{-- ポイントの付く予定・付いた（核の部品。ADR 0068） --}}
            <x-storefront::order-points :points="$order->points" />
            {{-- ギフトカードで払った額とカードの残り（核の部品。ADR 0076） --}}
            <x-storefront::order-gift-card :gift-card="$order->giftCard" />
        </section>
        {{-- 支払いの様子（核の部品。コンビニ払いの入金待ちと払込票の画面・払われた手段。ADR 0058） --}}
        <x-storefront::payment-status :order="$order" />
        {{-- App のリンク（レビューを書く・領収書など。核の部品。使っている App が出すものが無ければ何も描かない） --}}
        <x-storefront::order-links :links="$order->links" />
    </div>
@endsection
