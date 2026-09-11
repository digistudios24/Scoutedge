@extends('errors::layout')

@section('title', 'Maintenance · ScoutEdge')

@section('code', '503')

@section('message')
    Under maintenance.
@endsection

@section('detail')
    The app is briefly offline for maintenance. It'll be back shortly.
@endsection

@section('cta_href', route('home'))
@section('cta_label', 'Back to home')
