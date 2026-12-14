@extends('theme-parent::layout')

@section('content')
    <h1 data-test="child-products">{{ $list->title() }}</h1>
@endsection
