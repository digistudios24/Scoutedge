@extends('errors::layout')

@section('title', 'Something went wrong · ScoutEdge')

@section('code', '500')

@section('message')
    Something broke on our end.
@endsection

@section('detail')
    The server hiccupped filing that request. Try again in a moment, or head back to the board.
@endsection

@section('cta_href', route('home'))
@section('cta_label', 'Back to home')
