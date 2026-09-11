@extends('errors::layout')

@section('title', 'Session expired · ScoutEdge')

@section('code', '419')

@section('message')
    Your session expired.
@endsection

@section('detail')
    Nothing broken — this happens if you leave a page open too long or the server restarts. Just log in again.
@endsection

@section('cta_href', route('login'))
@section('cta_label', 'Log in')
