@extends('theme-parent::layout')

@section('content')
    @foreach ($page as $section)
        @include($section->view, ['section' => $section])
    @endforeach
@endsection
