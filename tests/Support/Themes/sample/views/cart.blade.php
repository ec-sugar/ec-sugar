@extends('theme-sample::layout')

{{-- カート（任意の画面）: テーマが持てば核の既定の画面の代わりにこれで描く --}}
@section('content')
    <h1 data-test="sample-cart">{{ $cart->count }}</h1>
@endsection
