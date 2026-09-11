@extends('errors::layout')

@section('title', 'Not authenticated · ScoutEdge')

@section('code', '401')

@section('message')
    Log in first.
@endsection

@section('detail')
    You need to be signed in to reach that page.
@endsection

@section('cta_href', route('login'))
@section('cta_label', 'Log in')
