{{--
    注文の入力。核の既定の画面（ADR 0028 の 4）。テーマが checkout の画面を持てばそちらで描く。テーマの外枠の中に描く。
    $cart（CartView）、$form（CheckoutForm: value()・name()・id()・error()・hasErrors()・sameAsBuyer()・prefectures()・giftAvailable()・gift()・delivery()〔お届け日時の選択肢。ADR 0059〕・
    optInOffer()・optIn()・orderFields()〔店が足した注文の項目。ADR 0066〕・charges()〔App の料金の欄。ADR 0078〕）。$cart->needsShipping() が偽（送らない品だけの注文）ならお届け先の欄を出さない。
    個人情報を入れる画面なので、動き（アニメーション）を足さない（docs/design/motion.md）
--}}
@extends($theme->view('layout'))

@section('title', 'ご注文の手続き — '.$shop->name)

@section('content')
    <div class="sugar-purchase sugar-purchase--wide">
        <ol class="sugar-purchase__steps" aria-label="ご注文の手順">
            <li aria-current="step">1 お届け先の入力</li>
            <li aria-hidden="true">›</li>
            <li>2 ご注文の確認</li>
            <li aria-hidden="true">›</li>
            <li>3 お支払い</li>
        </ol>
        <h1 class="sugar-purchase__title">お届け先の入力</h1>

        @if ($form->hasErrors())
            <p role="alert" class="sugar-purchase__notice sugar-purchase__notice--alert" data-test="checkout-errors">入力内容に誤りがあります。各項目の下のメッセージをご確認ください。</p>
        @endif

        <div class="sugar-purchase__columns">
            {{-- 会員の登録した届け先から選ぶ（核の部品。会員でなければ何も出さない） --}}
            <x-storefront::saved-addresses :form="$form" />
            <form method="post" action="{{ route('storefront.checkout.submit') }}" class="sugar-checkout__form" novalidate>
                @csrf
                <fieldset class="sugar-checkout__fieldset">
                    <legend class="sugar-checkout__legend">ご依頼主</legend>
                    <x-storefront::input-field :field="\App\Storefront\View\AddressInputs::email($form)" />
                    <x-storefront::address-fields :form="$form" prefix="buyer" />
                </fieldset>

                {{-- 贈り物として送る（核の部品。贈り物の App を使う店だけ。選ぶと data-ship-to のお届け先の欄を隠す。ADR 0055） --}}
                <x-storefront::gift-fields :form="$form" />

                {{-- お届け先は送る品のある注文だけ（ダウンロードなど送らない品だけの注文では聞かない） --}}
                @if ($cart->needsShipping())
                    <fieldset class="sugar-checkout__fieldset" data-ship-to>
                        <legend class="sugar-checkout__legend">お届け先</legend>
                        <label class="sugar-checkout__check">
                            <input type="hidden" name="same_as_buyer" value="0">
                            <input type="checkbox" name="same_as_buyer" value="1" @checked($form->sameAsBuyer()) data-same-as-buyer data-test="same-as-buyer">
                            ご依頼主と同じ
                        </label>
                        <div data-recipient-fields>
                            <x-storefront::address-fields :form="$form" prefix="recipient" />
                        </div>
                    </fieldset>
                @endif

                {{-- お届け日時（核の部品。店が受けるときだけ。選択肢はサーバーが作る。贈り物を選ぶと隠す。ADR 0059） --}}
                <x-storefront::delivery-fields :form="$form" />

                {{-- 注文の項目（核の部品。店が足した欄だけ。のしの有無・ご要望など。ADR 0066） --}}
                <x-storefront::order-fields :form="$form" />

                {{-- ラッピング・のしなど App の料金の欄（核の部品。料金の口を持つ App を使う店で、選べる商品がある時だけ。ADR 0078） --}}
                <x-storefront::charge-fields :form="$form" />
                {{-- 年齢の確認（核の部品。年齢の要る品のある時だけ。生年月日と「20 歳以上です」。ADR 0077） --}}
                <x-storefront::age-check :offer="$form->ageOffer()" />

                {{-- ポイントを使う（核の部品。会員で残高がある時だけ。ADR 0068） --}}
                <x-storefront::points-fields :form="$form" />
                {{-- ギフトカードの欄（核の部品。ADR 0076） --}}
                <x-storefront::gift-card-fields :form="$form" />

                {{-- お支払いの方法（核の部品。銀行振込・代金引換を使う店だけ。ADR 0074） --}}
                <x-storefront::payment-choice :form="$form" />

                {{-- お知らせのメールを受け取る（核の部品。App「メルマガ・一斉メール」を使う店だけ。いつも選んでいない状態から） --}}
                <x-storefront::opt-in :form="$form" />

                <div class="sugar-purchase__actions">
                    <a href="{{ route('storefront.cart') }}" class="sugar-purchase__link">カートに戻る</a>
                    <button type="submit" class="sugar-purchase__button sugar-purchase__button--submit" data-test="to-confirm">ご注文の確認へ</button>
                </div>
            </form>

            <aside aria-labelledby="summary-title" class="sugar-purchase__summary sugar-purchase__summary--compact">
                <h2 id="summary-title" class="sugar-purchase__summary-title">ご注文の内容</h2>
                <ul class="sugar-purchase__items">
                    @foreach ($cart->lines as $line)
                        @if ($line['purchasable'])
                            <li class="sugar-purchase__row"><span>{{ $line['title'] }} × {{ $line['quantity'] }}</span><span class="sugar-purchase__amount">{{ $line['lineTotalLabel'] }}</span></li>
                        @endif
                    @endforeach
                </ul>
                <div class="sugar-purchase__row sugar-purchase__row--rule"><span>小計</span><span class="sugar-purchase__amount">{{ $cart->subtotalLabel() }}</span></div>
                @if ($cart->discountLabel())
                    <div class="sugar-purchase__row" data-test="checkout-discount"><span>{{ $cart->discountName }}</span><span class="sugar-purchase__amount">{{ $cart->discountLabel() }}</span></div>
                @endif
                <div class="sugar-purchase__row"><span>送料</span><span class="sugar-purchase__amount">{{ $cart->shippingLabel() }}</span></div>
                @if ($cart->shippingNote())
                    <p class="sugar-purchase__note" data-test="checkout-shipping-note">{{ $cart->shippingNote() }}</p>
                @endif
                <div class="sugar-purchase__row sugar-purchase__row--rule sugar-purchase__row--grand"><span>合計</span><span class="sugar-purchase__amount">{{ $cart->totalLabel() }}</span></div>
            </aside>
        </div>
    </div>
@endsection
