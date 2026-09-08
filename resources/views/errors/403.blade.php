@extends('errors::layout')

@section('title', 'Forbidden · ScoutEdge')

@section('code', '403')

@section('message')
    Not your board.
@endsection

@section('detail')
    You're logged in, but this surface belongs to a different role.
@endsection

@section('cta_href', route('home'))
@section('cta_label', 'Back to home')
