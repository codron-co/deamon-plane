{{--
    The customer's mail panel. $panel is the options array of MailPanel.mount() (see the comment at
    the top of public/js/mail-panel.js); the script mounts itself on the data-mail-panel element.
--}}
@extends('mail-portal.layout')

@section('title', 'E-posta yönetimi · '.($panel['header']['title'] ?? ''))

@section('content')
    <main data-mail-panel="{{ json_encode($panel, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) }}"></main>
    <noscript>
        <p class="mail-panel mp-text">E-posta yönetimi için tarayıcınızda JavaScript açık olmalı.</p>
    </noscript>
@endsection

@push('scripts')
    <script src="{{ asset('js/mail-panel.js') }}?v={{ filemtime(public_path('js/mail-panel.js')) }}" defer></script>
@endpush
