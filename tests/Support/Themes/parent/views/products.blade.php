@extends('theme-parent::layout')

@section('content')
    <h1 data-test="parent-products">{{ $list->title() }}</h1>
@endsection
