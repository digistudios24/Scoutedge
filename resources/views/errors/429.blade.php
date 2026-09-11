@extends('errors::layout')

@section('title', 'Too many requests · ScoutEdge')

@section('code', '429')

@section('message')
    Slow down.
@endsection

@section('detail')
    Too many requests in a short window. Wait a moment and try again.
@endsection

@section('cta_href', route('home'))
@section('cta_label', 'Back to home')
