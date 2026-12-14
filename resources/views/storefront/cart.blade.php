{{--
    カート。核の既定の画面（ADR 0028 の 4）。テーマが cart の画面を持てばそちらで描く。テーマの外枠の中に描く。
    $cart（CartView: lines・subtotal・count、subtotalLabel()・discountLabel()・discountName・discountHint・couponCode・isEmpty()・hasNotices()）、$flash（message・error）。
    見た目は核の CSS（resources/storefront/purchase.css の .sugar-purchase・.sugar-cart）で、テーマは CSS の変数で整える（docs/design/theme-api.md）。
    data-cart-* の印は核の JavaScript（cart.js）が読み、読み込み直さずに数と小計を書き換える
--}}
@extends($theme->view('layout'))

@section('title', 'カート — '.$shop->name)

@section('content')
    <div class="sugar-purchase sugar-purchase--wide" data-cart-page>
        <h1 class="sugar-purchase__title">カート</h1>

        <p role="status" class="sugar-purchase__notice" data-test="cart-message" data-cart-page-message @if (! $flash['message']) hidden @endif>{{ $flash['message'] }}</p>
        @if ($flash['error'])
            <p role="alert" class="sugar-purchase__notice sugar-purchase__notice--alert" data-test="cart-error">{{ $flash['error'] }}</p>
        @endif

        @if ($cart->isEmpty())
            <div class="sugar-cart__empty" data-test="cart-empty">
                <p class="sugar-cart__empty-text">カートは空です。</p>
                <a href="{{ route('storefront.products') }}" class="sugar-purchase__button">商品を見る</a>
            </div>
        @else
            <div class="sugar-purchase__columns">
                <ul class="sugar-cart__lines">
                    @foreach ($cart->lines as $line)
                        <li class="sugar-cart__line" data-test="cart-line" data-cart-line="{{ $line['lineId'] }}" @if (! $line['purchasable']) data-unavailable @endif>
                            <div class="sugar-cart__photo">
                                @if ($line['card']?->photo)
                                    <img src="{{ $line['card']->photo->url('medium') }}" width="{{ $line['card']->photo->width }}" height="{{ $line['card']->photo->height }}" alt=""
                                         loading="lazy" decoding="async">
                                @endif
                            </div>
                            <div class="sugar-cart__body">
                                <div class="sugar-cart__head">
                                    <div class="sugar-cart__info">
                                        @if ($line['card'])
                                            <a href="{{ $line['card']->url() }}" class="sugar-cart__title">{{ $line['title'] }}</a>
                                            <span class="sugar-cart__price">{{ $line['card']->priceLabel() }} <span class="sugar-cart__tax">税込</span></span>
                                            @if ($line['card']->preorder !== null)
                                                {{-- 予約の商品（ADR 0073）: 「予約商品（11月20日ごろ発送）」 --}}
                                                <span class="sugar-cart__preorder" data-test="cart-preorder">{{ $line['card']->preorderLabel() }}</span>
                                            @endif
                                        @else
                                            <span class="sugar-cart__title sugar-cart__title--gone">{{ $line['title'] }}</span>
                                        @endif
                                    </div>
                                    <span class="sugar-cart__total" data-field="total">{{ $line['lineTotalLabel'] }}</span>
                                </div>
                                {{-- 注文できない行（data-unavailable）は合計を打ち消す。知らせの欄は無くても置いて隠す（数を変えたとき、核の部品が両方を書き換える） --}}
                                <p class="sugar-cart__notice" data-test="cart-notice" data-field="notice" @if (! $line['notice']) hidden @endif>{{ $line['notice'] }}</p>
                                <div class="sugar-cart__actions">
                                    {{-- 数は「− 数 +」。押すと 1 つ減らした・増やした数を送る（JavaScript が無くても動く）。1 個のときの − は押せない（消すのは「外す」） --}}
                                    <form method="post" action="{{ route('storefront.cart.quantity', ['lineId' => $line['lineId']]) }}" class="sugar-cart__stepper" data-test="line-stepper" data-cart-line-form>
                                        @csrf
                                        <button type="submit" name="quantity" value="{{ $line['quantity'] - 1 }}" class="sugar-cart__step"
                                                aria-label="{{ $line['title'] }}を 1 つ減らす" @disabled($line['quantity'] <= 1) data-test="decrease" data-step-button="-1">−</button>
                                        <span class="sugar-cart__quantity" aria-live="polite" data-test="line-quantity" data-field="quantity">{{ $line['quantity'] }}</span>
                                        <button type="submit" name="quantity" value="{{ $line['quantity'] + 1 }}" class="sugar-cart__step"
                                                aria-label="{{ $line['title'] }}を 1 つ増やす" @disabled($line['quantity'] >= $line['maxQuantity']) data-test="increase" data-step-button="1">+</button>
                                    </form>
                                    <form method="post" action="{{ route('storefront.cart.remove', ['lineId' => $line['lineId']]) }}" data-cart-line-form>
                                        @csrf
                                        <button type="submit" class="sugar-cart__remove" data-test="remove-line">削除</button>
                                    </form>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ul>

                <aside aria-labelledby="summary-title" class="sugar-purchase__summary">
                    <h2 id="summary-title" class="sugar-purchase__summary-title">ご注文の内容</h2>
                    <div class="sugar-purchase__row">
                        <span class="sugar-purchase__small">小計（<span data-cart-total-count>{{ $cart->count }}</span> 点）</span>
                        <span class="sugar-purchase__amount" data-test="cart-subtotal" data-cart-subtotal>{{ $cart->subtotalLabel() }}</span>
                    </div>
                    {{-- 値引き・送料の添え書きの行は、無ければ hidden の class で隠す（核の部品が数を変えたときに付け外しする） --}}
                    <div class="sugar-purchase__row sugar-purchase__small {{ $cart->discountLabel() ? '' : 'hidden' }}" data-cart-discount-row>
                        <span data-test="cart-discount-name" data-cart-discount-name>{{ $cart->discountName ?? '値引き' }}</span>
                        <span class="sugar-purchase__amount" data-test="cart-discount" data-cart-discount>{{ $cart->discountLabel() }}</span>
                    </div>
                    <div class="sugar-purchase__row sugar-purchase__small">
                        <span>送料</span>
                        <span class="sugar-purchase__amount" data-test="cart-shipping" data-cart-shipping>{{ $cart->shippingLabel() }}</span>
                    </div>
                    <p class="sugar-purchase__note sugar-purchase__note--accent {{ $cart->freeShippingNote() ? '' : 'hidden' }}" data-test="free-shipping-note" data-cart-free-note>{{ $cart->freeShippingNote() }}</p>
                    <p class="sugar-purchase__note {{ $cart->shippingNote() ? '' : 'hidden' }}" data-test="shipping-note" data-cart-shipping-note>{{ $cart->shippingNote() }}</p>
                    {{-- 次に届く自動の割引の一言（核の部品。無ければ隠す。ADR 0065） --}}
                    <x-storefront::discount-hint :cart="$cart" />
                    {{-- 1 回のご注文の下限に届いていない時の一言（核の部品。ADR 0109） --}}
                    <x-storefront::minimum-notice :cart="$cart" />
                    {{-- 付くポイントの一言（核の部品。ADR 0068） --}}
                    <x-storefront::points-note :points="$cart->points" />
                    <x-storefront::coupon-form :cart="$cart" />
                    <div class="sugar-purchase__row sugar-purchase__row--total">
                        <span class="sugar-purchase__small sugar-purchase__strong">合計</span>
                        <span class="sugar-purchase__amount sugar-purchase__amount--large" data-test="cart-total" data-cart-total>{{ $cart->totalLabel() }}</span>
                    </div>
                    <p class="sugar-purchase__note">税込み。</p>
                    <a href="{{ route('storefront.checkout') }}" class="sugar-purchase__button" data-test="to-checkout">注文へ進む</a>
                    <a href="{{ route('storefront.products') }}" class="sugar-purchase__link sugar-purchase__link--center">買い物を続ける</a>
                </aside>
            </div>
        @endif
    </div>
@endsection
