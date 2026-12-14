// 商品の写真のスライダー（核の部品 <x-storefront::photo-slider>。ADR 0028 の 4）。テーマではなく核が持つ JavaScript（ADR 0020）。
// - JS が無くても、CSS の横のスクロール（scroll-snap）で全部の写真に届く。ここは前後のボタン・点・今の位置（「2 / 5」）・左右のキーを足すだけ
// - 今の位置はスクロールの位置から読む（指で送っても、ボタンで送っても同じ）。読み上げには送り終えてから 1 回だけ知らせる（role="status"）
// - 自動では送らない（docs/design/motion.md の「何もしていないのに動き続けるもの」）。動きを減らす設定と強さ none では、すぐ移る
// - 横に送れない時（パソコンの幅で縦に並べるテーマ）は、ボタンと点を隠し、スクロールの枠をキーボードの止まり先から外す
// - 種類を選んで 1 枚目の写真が替わったら、variants.js が showPhoto() でその写真へ送る
//
// 店頭の CSP と Trusted Types のまま動くように、HTML の文字列は差し込まない（文字は textContent、属性は決まったものだけ）。
import './photo-slider.css';
import { motionLevel } from './motion.js';

// 外枠 → 操作（showPhoto から使う）
const sliders = new WeakMap();

function wire(root) {
    const track = root.querySelector('[data-photo-slider-track]');
    const slides = track ? [...track.querySelectorAll(':scope > [data-photo-slider-slide]')] : [];

    if (!track || slides.length < 2) {
        return;
    }

    const prev = root.querySelector('[data-photo-slider-prev]');
    const next = root.querySelector('[data-photo-slider-next]');
    const nav = root.querySelector('[data-photo-slider-nav]');
    const dots = [...root.querySelectorAll('[data-photo-slider-dot]')];
    const count = root.querySelector('[data-photo-slider-count]');
    const status = root.querySelector('[data-photo-slider-status]');
    let current = 0;
    let frame = 0;
    let announce = 0;

    // スクロールの位置にいちばん近い写真（写真の枠の左端は、スクロールの枠〔position: relative〕から測る）
    const nearest = () => {
        let best = 0;

        slides.forEach((slide, index) => {
            if (Math.abs(slide.offsetLeft - track.scrollLeft) < Math.abs(slides[best].offsetLeft - track.scrollLeft)) {
                best = index;
            }
        });

        return best;
    };

    const render = (index) => {
        current = index;
        prev?.setAttribute('aria-disabled', String(index === 0));
        next?.setAttribute('aria-disabled', String(index === slides.length - 1));
        dots.forEach((dot, at) => (at === index ? dot.setAttribute('aria-current', 'true') : dot.removeAttribute('aria-current')));

        if (count) {
            count.textContent = `${index + 1} / ${slides.length}`;
        }
    };

    // 読み上げは送り終えてから（なめらかなスクロールの途中の位置を次々に読ませない）
    const speak = () => {
        clearTimeout(announce);
        announce = setTimeout(() => {
            if (status) {
                status.textContent = `${slides.length} 枚中 ${current + 1} 枚目`;
            }
        }, 250);
    };

    // 横に送れるか（パソコンの幅で縦に並べている時は送れない）
    const scrollable = () => track.scrollWidth > track.clientWidth + 1;

    const go = (index) => {
        const target = Math.max(0, Math.min(slides.length - 1, index));
        track.scrollTo({ left: slides[target].offsetLeft, behavior: motionLevel() === 'none' ? 'auto' : 'smooth' });
    };

    track.addEventListener('scroll', () => {
        cancelAnimationFrame(frame);
        frame = requestAnimationFrame(() => {
            const index = nearest();

            if (index !== current) {
                render(index);
                speak();
            }
        });
    }, { passive: true });

    prev?.addEventListener('click', () => current > 0 && go(current - 1));
    next?.addEventListener('click', () => current < slides.length - 1 && go(current + 1));
    dots.forEach((dot, index) => dot.addEventListener('click', () => go(index)));

    // 横に送れるかで、ボタンと点を出し入れする（送れない時はスクロールの枠をキーボードの止まり先から外す）
    const fit = () => {
        const on = scrollable();

        for (const part of [prev, next, nav]) {
            if (part) {
                part.hidden = !on;
            }
        }

        if (on) {
            track.setAttribute('tabindex', '0');
        } else {
            track.removeAttribute('tabindex');
        }

        render(on ? nearest() : 0);
    };

    // 左右のキー（と最初・最後）。スクロールの枠・ボタン・点のどこにいても送る
    root.addEventListener('keydown', (event) => {
        if (!scrollable() || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }

        const to = { ArrowLeft: current - 1, ArrowRight: current + 1, Home: 0, End: slides.length - 1 }[event.key];

        if (to !== undefined) {
            event.preventDefault();
            go(to);
        }
    });

    // 幅が変わったら（スマホを横にした・窓の幅を変えた）、出し入れをやり直す
    let resizing = 0;
    window.addEventListener('resize', () => {
        cancelAnimationFrame(resizing);
        resizing = requestAnimationFrame(fit);
    });

    root.setAttribute('data-photo-slider-ready', '');
    fit();
    sliders.set(root, { go, slides });
}

// 写真を見せる（種類を選んで写真が替わった時。variants.js から）。スライダーの中の写真でなければ何もしない
export function showPhoto(image) {
    const root = image?.closest?.('[data-photo-slider]');
    const slider = root ? sliders.get(root) : null;
    const index = slider ? slider.slides.findIndex((slide) => slide.contains(image)) : -1;

    if (index >= 0) {
        slider.go(index);
    }
}

for (const root of document.querySelectorAll('[data-photo-slider]')) {
    wire(root);
}
