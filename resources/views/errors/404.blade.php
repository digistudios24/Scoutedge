@extends('errors::layout')

@section('title', 'Not found · ScoutEdge')

@section('code', '404')

@section('message')
    That page isn't on the board.
@endsection

@section('detail')
    The read you're looking for either doesn't exist or you don't have access.
@endsection

@section('cta_href', route('home'))
@section('cta_label', 'Back to home')
