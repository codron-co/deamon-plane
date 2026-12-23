{{-- A page with nothing to fill in: $title, $text and an optional $link ({url, label}). --}}
@extends('mail-portal.layout')

@section('title', $title)

@section('form')
    <h1 class="mp-title">{{ $title }}</h1>
    <p class="mp-sub">{{ $text }}</p>
    @isset($link)
        <p class="mp-links"><a class="mp-link" href="{{ $link['url'] }}">{{ $link['label'] }}</a></p>
    @endisset
@endsection
