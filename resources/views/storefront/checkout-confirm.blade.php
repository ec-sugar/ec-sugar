{{--
    注文の最終確認（特定商取引法の最終確認の画面）。核の既定の画面（ADR 0028 の 4）。テーマが checkout-confirm の画面を持てばそちらで描く。
    $order（CheckoutSummary: cart・input（buyer・recipient・gift〔贈り物の差出人とメッセージ。ADR 0055〕、shipTo()）・delivery・returns・orderKey・payable、paymentMethod()・paymentTiming()・
    addressLine()・fingerprint()・unavailableNotice()・deliveryLabel()〔お届け日時のご希望。ADR 0059〕・placeNote()〔確定のボタンの下の一言。ADR 0074〕・payment・cart->paymentFeeLabel()〔代引き手数料〕・
    orderFields〔注文の項目の値。ADR 0066〕・cart->points〔ADR 0068〕・cart->giftCard〔ADR 0076〕・charges〔App の料金の選んだ内容。ADR 0078〕）、$flash（error）。
    分量・支払総額・支払いの方法と時期・引き渡しの時期・返品の条件を、確定のボタンの前にまとめて出す。個人情報を出す画面なので、動きを足さない
--}}
@extends($theme->view('layout'))

@section('title', 'ご注文の確認 — '.$shop->name)

@section('content')
    <div class="sugar-purchase sugar-purchase--confirm">
        <ol class="sugar-purchase__steps" aria-label="ご注文の手順">
            <li>1 お届け先の入力</li>
            <li aria-hidden="true">›</li>
            <li aria-current="step">2 ご注文の確認</li>
            <li aria-hidden="true">›</li>
            <li>3 お支払い</li>
        </ol>
        <h1 class="sugar-purchase__title">ご注文の確認</h1>
        @if ($flash['error'])
            <p role="alert" class="sugar-purchase__notice sugar-purchase__notice--alert" data-test="order-error">{{ $flash['error'] }}</p>
        @endif
        <p class="sugar-purchase__lead">まだご注文は確定していません。内容をご確認のうえ、いちばん下の「注文を確定する」を押してください。</p>

        <section aria-labelledby="items-title" class="sugar-confirm__section">
            <h2 id="items-title" class="sugar-purchase__heading">ご注文の商品</h2>
            <ul class="sugar-confirm__lines">
                @foreach ($order->cart->lines as $line)
                    @if ($line['purchasable'])
                        <li class="sugar-confirm__line" data-test="confirm-line">
                            <span>{{ $line['title'] }}@if ($line['card']?->reducedTax()) ※@endif</span>
                            <span class="sugar-confirm__figures"><span class="sugar-confirm__quantity">{{ $line['quantity'] }} 点</span><span class="sugar-purchase__amount">{{ $line['lineTotalLabel'] }}</span></span>
                        </li>
                    @endif
                @endforeach
            </ul>
            <dl class="sugar-confirm__amounts">
                <div class="sugar-purchase__row"><dt>小計</dt><dd class="sugar-purchase__amount">{{ $order->cart->subtotalLabel() }}</dd></div>
                @if ($order->cart->discountLabel())
                    <div class="sugar-purchase__row" data-test="confirm-discount"><dt>{{ $order->cart->discountName }}</dt><dd class="sugar-purchase__amount">{{ $order->cart->discountLabel() }}</dd></div>
                @endif
                {{-- 入れたコードを使わない理由（使えない・自動の割引の方が得。ADR 0054・0065） --}}
                @if ($order->cart->couponNoticeForConfirm())
                    <p class="sugar-purchase__note sugar-purchase__note--ink" data-test="confirm-coupon-notice">{{ $order->cart->couponNoticeForConfirm() }}</p>
                @endif
                <div class="sugar-purchase__row"><dt>送料</dt><dd class="sugar-purchase__amount" data-test="confirm-shipping">{{ $order->cart->shippingLabel() }}</dd></div>
                @if ($order->cart->shippingNote())
                    <p class="sugar-purchase__note" data-test="confirm-shipping-note">{{ $order->cart->shippingNote() }}</p>
                @endif
                {{-- 使ったポイント（核の部品。ADR 0068） --}}
                <x-storefront::points-used :points="$order->cart->points" />
                {{-- App の料金の行（ラッピング・のしなど。核の部品。ADR 0078） --}}
                <x-storefront::charges-used :cart="$order->cart" />
                {{-- 代引き手数料（代金引換を選んだ時だけ。ADR 0074） --}}
                @if ($order->cart->paymentFeeLabel())
                    <div class="sugar-purchase__row" data-test="confirm-cod-fee"><dt>代引き手数料</dt><dd class="sugar-purchase__amount">{{ $order->cart->paymentFeeLabel() }}</dd></div>
                @endif
                <div class="sugar-purchase__row sugar-confirm__total"><dt>お支払いの合計 <span class="sugar-confirm__tax">税込み</span></dt><dd class="sugar-purchase__amount" data-test="confirm-total">{{ $order->cart->totalLabel() }}</dd></div>
                {{-- ギフトカードでのお支払いとお支払いの額（核の部品。合計は変えない。ADR 0076） --}}
                <x-storefront::gift-card-used :cart="$order->cart" />
            </dl>
            {{-- 税率ごとの内訳（核の部品。ADR 0063） --}}
            <x-storefront::tax-breakdown :taxes="$order->cart->taxBreakdown()" />
            {{-- 付くポイントの一言（核の部品。ADR 0068） --}}
            <x-storefront::points-note :points="$order->cart->points" />
        </section>

        <section aria-labelledby="address-title" class="sugar-confirm__parties">
            <h2 id="address-title" class="sugar-purchase__visually-hidden">ご依頼主とお届け先</h2>
            <div class="sugar-confirm__party" data-test="confirm-buyer">
                <h3 class="sugar-confirm__party-title">ご依頼主</h3>
                <p>{{ $order->input->buyer['name'] }} 様</p>
                <p>{{ $order->addressLine($order->input->buyer) }}</p>
                <p>{{ $order->input->buyer['phone'] }}</p>
                <p>{{ $order->input->buyer['email'] }}</p>
            </div>
            {{-- お届け先は送る品のある注文だけ --}}
            @if ($order->cart->needsShipping())
                <div class="sugar-confirm__party" data-test="confirm-recipient">
                    <h3 class="sugar-confirm__party-title">お届け先</h3>
                    @if ($order->input->gift !== null)
                        {{-- 贈り物（核の部品。住所はお相手が入れる。ADR 0055） --}}
                        <x-storefront::gift-summary :gift="$order->input->gift" />
                    @elseif ($order->input->recipient === null)
                        <p class="sugar-confirm__same">ご依頼主と同じ</p>
                    @else
                        <p>{{ $order->input->recipient['name'] }} 様</p>
                        <p>{{ $order->addressLine($order->input->recipient) }}</p>
                        <p>{{ $order->input->recipient['phone'] }}</p>
                    @endif
                </div>
            @endif
        </section>

        <section aria-labelledby="terms-title" class="sugar-confirm__terms">
            <h2 id="terms-title" class="sugar-purchase__heading">お支払いとお届け</h2>
            <dl class="sugar-confirm__table">
                <dt>お支払いの方法</dt><dd>{{ $order->paymentMethod() }}</dd>
                <dt>お支払いの時期</dt><dd>{{ $order->paymentTiming() }}</dd>
                <dt>お届けの目安</dt><dd class="sugar-confirm__text" data-test="confirm-delivery">{{ $order->delivery ?? '「特定商取引法に基づく表記」をご覧ください。' }}</dd>
                <dt>返品・交換</dt><dd class="sugar-confirm__text" data-test="confirm-returns">{{ $order->returns ?? '「特定商取引法に基づく表記」をご覧ください。' }}</dd>
            </dl>
            {{-- お届け日時のご希望（核の部品。店が受けていない・贈り物なら何も出さない。ADR 0059） --}}
            <x-storefront::delivery-summary :label="$order->deliveryLabel()" />
            {{-- 注文の項目の値（核の部品。値のある欄だけ。ADR 0066） --}}
            <x-storefront::order-fields-summary :fields="$order->orderFields" />
            {{-- App の料金の選んだ内容（ラッピング・のしと名入れ。核の部品。ADR 0078） --}}
            <x-storefront::charges-summary :items="$order->charges" />
            {{-- 年齢の確認（核の部品。年齢の要る品のある時だけ。ADR 0077） --}}
            <x-storefront::age-check-summary :answer="$order->input->age" />
            <p class="sugar-purchase__note">そのほかの条件は <a href="{{ route('storefront.legal') }}" class="sugar-purchase__inline-link">特定商取引法に基づく表記</a> をご覧ください。</p>
        </section>

        <div class="sugar-purchase__actions">
            <a href="{{ route('storefront.checkout') }}" class="sugar-purchase__link" data-test="back-to-input">入力に戻る</a>
            @if ($order->payable)
                {{-- 確定は 1 回だけ（隠しの order_key で 1 回に絞る）。確認の画面で見せた内容と変わっていたら、サーバーが確定せずにここへ戻す --}}
                <form method="post" action="{{ route('storefront.checkout.place') }}" class="sugar-confirm__place">
                    @csrf
                    <input type="hidden" name="order_key" value="{{ $order->orderKey }}">
                    <input type="hidden" name="fingerprint" value="{{ $order->fingerprint() }}">
                    <button type="submit" class="sugar-purchase__button sugar-purchase__button--submit" data-test="place-order">注文を確定する</button>
                    <span class="sugar-purchase__note" data-test="place-note">{{ $order->placeNote() }}</span>
                </form>
            @else
                {{-- 支払いの準備ができていない店では確定できない（払えない注文で在庫を押さえない） --}}
                <p role="alert" class="sugar-purchase__notice sugar-purchase__notice--alert" data-test="payment-unavailable">{{ $order->unavailableNotice() }}</p>
            @endif
        </div>
    </div>
@endsection
