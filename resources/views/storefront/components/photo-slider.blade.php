{{--
    商品の写真のスライダー（核の部品。テーマ API 2 の付け足し。ADR 0028 の 4）。
    使い方: <x-storefront::photo-slider :photos="$product->photos" :title="$product->card->title" sizes="(min-width: 1024px) 55vw, 100vw" class="…" data-test="product-photos" />
    - $photos: list<ListingPhoto>（並び順）。1 枚目に data-variant-photo を付ける（種類を選ぶと variants.js が写真を替え、このスライダーを 1 枚目へ送る）
    - JavaScript が無くても、CSS の横のスクロール（scroll-snap＝1 枚ずつ止まる）で全部の写真に届く。スクロールの枠はキーボードでも動かせる（tabindex）
    - JavaScript があれば、核の部品（resources/storefront/photo-slider.js）が前後のボタン・今の位置（「2 / 5」と点）・左右のキーを動かす。
      自動では送らない。動きを減らす設定と強さ none では、なめらかなスクロールにしない
    - パソコンの幅（1024px 以上）の見せ方はテーマが選ぶ: wide="stack"（既定。今までどおり縦に並べる）か wide="slide"（パソコンでもスライダー）。
      スマホの幅はどちらもスライダー。外枠に data-photo-slider-wide で出る
    - 見た目は核の CSS（photo-slider.css。:where() で強さ 0）が、テーマの変数（--color-photo・--sugar-photo-radius〔無ければ --sugar-radius〕・
      --sugar-photo-gap）で決める。部品は class を持たない。属性（class・data-test など）は外枠に付く
    - 読み上げ: 2 枚以上なら外枠を「カルーセル」の区域にし、写真ごとに「5 枚中 2 枚目」、ボタンに名前、送ったら今の位置を知らせる（role="status"）
    - 写真が無ければ「写真なし」の枠、1 枚なら今までと同じ 1 枚の見え方（ボタンと点は出さない）
--}}
@props(['photos' => [], 'title' => '', 'sizes' => '100vw', 'wide' => 'stack'])
@if ($photos === [])
    <div {{ $attributes->merge(['data-photo-slider' => '', 'data-photo-slider-wide' => in_array($wide, ['stack', 'slide'], true) ? $wide : 'stack']) }}>
        <div data-photo-slider-none><span aria-hidden="true">写真なし</span></div>
    </div>
@elseif (count($photos) === 1)
    <div {{ $attributes->merge(['data-photo-slider' => '', 'data-photo-slider-wide' => in_array($wide, ['stack', 'slide'], true) ? $wide : 'stack']) }}>
        <div data-photo-slider-frame>
            <div data-photo-slider-track>
                <div data-photo-slider-slide>
                    <img src="{{ $photos[0]->url('large') }}" srcset="{{ $photos[0]->srcset() }}" sizes="{{ $sizes }}"
                         width="{{ $photos[0]->width }}" height="{{ $photos[0]->height }}" alt="{{ $photos[0]->alt }}" fetchpriority="high" decoding="async" data-variant-photo>
                </div>
            </div>
        </div>
    </div>
@else
    <div {{ $attributes->merge(['data-photo-slider' => '', 'data-photo-slider-wide' => in_array($wide, ['stack', 'slide'], true) ? $wide : 'stack']) }}
         role="region" aria-roledescription="カルーセル" aria-label="{{ $title !== '' ? $title.'の写真' : '商品の写真' }}">
        <div data-photo-slider-frame>
            <div id="photo-slider-{{ $photos[0]->id }}" data-photo-slider-track tabindex="0">
                @foreach ($photos as $photo)
                    <div data-photo-slider-slide role="group" aria-roledescription="スライド" aria-label="{{ $loop->count }} 枚中 {{ $loop->iteration }} 枚目">
                        <img src="{{ $photo->url('large') }}" srcset="{{ $photo->srcset() }}" sizes="{{ $sizes }}"
                             width="{{ $photo->width }}" height="{{ $photo->height }}" alt="{{ $photo->alt }}"
                             @if ($loop->first) fetchpriority="high" data-variant-photo @else loading="lazy" @endif decoding="async">
                    </div>
                @endforeach
            </div>
            {{-- 前後のボタン・点・今の位置は JavaScript が動く時だけ出す（hidden を外す）。JS が無ければ横のスクロールで送る --}}
            <button type="button" data-photo-slider-prev aria-controls="photo-slider-{{ $photos[0]->id }}" aria-label="前の写真" aria-disabled="true" hidden>
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M15 5l-7 7 7 7"/></svg>
            </button>
            <button type="button" data-photo-slider-next aria-controls="photo-slider-{{ $photos[0]->id }}" aria-label="次の写真" hidden>
                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 5l7 7-7 7"/></svg>
            </button>
        </div>
        <div data-photo-slider-nav hidden>
            <div data-photo-slider-dots>
                @foreach ($photos as $photo)
                    <button type="button" data-photo-slider-dot="{{ $loop->index }}" aria-controls="photo-slider-{{ $photos[0]->id }}" aria-label="{{ $loop->iteration }} 枚目の写真" @if ($loop->first) aria-current="true" @endif></button>
                @endforeach
            </div>
            <span data-photo-slider-count aria-hidden="true">1 / {{ count($photos) }}</span>
        </div>
        {{-- 送った後の今の位置（読み上げ）。最初は空にして、開いた時には読み上げない --}}
        <span data-photo-slider-status role="status"></span>
    </div>
@endif
