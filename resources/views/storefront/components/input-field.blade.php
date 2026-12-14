{{--
    入力欄 1 つ。核の部品。$field は App\Storefront\View\InputField（名前・値・誤り・見出し・印を呼ぶ側が決める）。
    見た目は核の CSS（resources/storefront/purchase.css の .sugar-field）。線の色は --sugar-field-border、角は --sugar-radius で、テーマが変えられる。
    郵便番号から住所を入れる印（data-postal-*）は核の JavaScript（cart.js）が読む
--}}
@props(['field'])
<label for="{{ $field->id }}" @class(['sugar-field', 'sugar-field--wide' => $field->wide])>
    <span class="sugar-field__label">{{ $field->label }} @if ($field->optional)<span class="sugar-field__optional">任意</span>@endif</span>
    @if ($field->type === 'select')
        <select id="{{ $field->id }}" name="{{ $field->name }}" @if ($field->autocomplete) autocomplete="{{ $field->autocomplete }}" @endif @required($field->required)
                @if ($field->error) aria-invalid="true" aria-describedby="{{ $field->id }}-error" @endif
                class="sugar-field__input" @if ($field->postal === 'prefecture') data-postal-prefecture @endif data-test="{{ $field->id }}">
            <option value="">選んでください</option>
            @foreach ($field->options as $option)
                <option value="{{ $option }}" @selected($field->value === $option)>{{ $option }}</option>
            @endforeach
        </select>
    @else
        <input id="{{ $field->id }}" name="{{ $field->name }}" type="{{ $field->type }}" value="{{ $field->value }}"
               @if ($field->autocomplete) autocomplete="{{ $field->autocomplete }}" @endif
               @if ($field->inputmode) inputmode="{{ $field->inputmode }}" @endif
               @if ($field->maxlength) maxlength="{{ $field->maxlength }}" @endif
               @required($field->required)
               @if ($field->postal === 'code') data-postal-code @elseif ($field->postal === 'city') data-postal-city @elseif ($field->postal === 'line1') data-postal-line1 @endif
               @if ($field->error) aria-invalid="true" aria-describedby="{{ $field->id }}-error" @endif
               class="sugar-field__input" data-test="{{ $field->id }}">
    @endif
    @if ($field->error)
        <span id="{{ $field->id }}-error" class="sugar-field__error" role="alert" @if ($field->errorTest) data-test="{{ $field->errorTest }}" @endif>{{ $field->error }}</span>
    @elseif ($field->hint)
        <span class="sugar-field__hint">{{ $field->hint }}</span>
    @endif
</label>
