{{-- 核の画面（CORE_PAGES）を親が上書きする。子が持たなければ、子で描く時もこれ（子 → 親 → 核） --}}
@extends('theme-parent::layout')

@section('content')
    <h1 data-test="parent-cart">親のカート</h1>
@endsection
