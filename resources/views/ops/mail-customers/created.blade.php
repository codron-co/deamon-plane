@extends('layouts.ops')

@section('title', $site->name)

@section('breadcrumbs')
    <a href="{{ route('ops.mail-customers.index') }}">{{ __('mail_customers.title') }}</a>
    <span aria-hidden="true">/</span>
    <span>{{ __('mail_customers.created.title') }}</span>
@endsection

@php
    /** @var array<string, mixed> $result MailCustomerSetup::create() */
    $domain = $site->comailDomains->firstWhere('is_primary', true);
    $dns = $domain?->dns_checked_at === null ? null : $domain->dnsSummary();
    $manager = $result['manager'];
    $hasLinks = collect($result['mailboxes'])->contains(fn ($row) => $row['url'] !== null) || ($manager['url'] ?? null) !== null;
@endphp

@section('content')
    <div class="mc-form" data-mail-created>
        <p class="{{ $result['complete'] ? 'ops-flash' : 'ops-alert ops-alert-warning' }}" role="{{ $result['complete'] ? 'status' : 'alert' }}">{{ __($result['complete'] ? 'mail_customers.created.done' : 'mail_customers.created.partly', ['name' => $site->name]) }}</p>
        @if ($hasLinks)
            <p class="mc-text">{{ __('mail_customers.created.once') }}</p>
        @endif

        <section class="site-card">
            <h2 class="mc-title">{{ __('mail_customers.created.domain') }}</h2>
            <p class="mc-text">{{ __($result['adopted'] ? 'mail_customers.created.domain_adopted' : 'mail_customers.created.domain_new', ['domain' => $site->primary_domain]) }}</p>
            @if ($result['adopted'])
                <p class="mc-text">
                    @if ($result['found'] === null)
                        {{ __('mail_customers.created.found_unknown') }}
                    @elseif ($result['found']['mailboxes'] === [])
                        {{ __('mail_customers.created.found_no_boxes', ['aliases' => $result['found']['aliases']]) }}
                    @else
                        {{ __('mail_customers.created.found', ['boxes' => implode(', ', $result['found']['mailboxes']), 'aliases' => $result['found']['aliases']]) }}
                    @endif
                </p>
                @if ($domain && ! $domain->isMailcowActive())
                    <p class="mc-text mc-strong">{{ __('mail_customers.created.domain_closed') }}</p>
                @endif
                <p class="mc-text">{{ __('mail_customers.created.limits') }}</p>
            @endif
            @if (filled($domain?->last_error))
                <p class="mc-text mc-strong">{{ $domain->last_error }}</p>
            @endif
            <p class="mc-text">{{ $dns === null ? __('mail_customers.created.dns_unknown') : __('mail_customers.created.dns', $dns) }}</p>
        </section>

        @if ($result['mailboxes'] !== [])
            <section class="site-card">
                <h2 class="mc-title">{{ __('mail_customers.created.boxes') }}</h2>
                <ul class="mc-results">
                    @foreach ($result['mailboxes'] as $row)
                        <li>
                            <strong>{{ $row['address'] }}</strong>
                            <p class="mc-text {{ $row['message'] !== null ? 'mc-danger' : '' }}">
                                @if ($row['status'] === 'exists')
                                    {{ __('mail_customers.created.box_exists') }}
                                @elseif ($row['status'] === 'failed')
                                    {{ __('mail_customers.created.box_failed', ['reason' => $row['message']]) }}
                                @elseif ($row['url'] === null)
                                    {{ __('mail_customers.created.box_no_link', ['reason' => $row['message']]) }}
                                @else
                                    {{ __('mail_customers.created.box_created', ['at' => \Illuminate\Support\Carbon::parse($row['expires_at'])->timezone(config('app.timezone'))->format('d.m.Y H:i')]) }}
                                @endif
                            </p>
                            @if ($row['url'] !== null)
                                @include('ops.mail-customers._once', ['url' => $row['url'], 'label' => __('mail_customers.created.link_for', ['address' => $row['address']])])
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($manager !== null)
            <section class="site-card">
                <h2 class="mc-title">{{ __('mail_customers.created.manager') }}</h2>
                <strong>{{ $manager['email'] }}</strong>
                @if ($manager['url'] === null)
                    <p class="mc-text mc-danger">{{ __('mail_customers.created.manager_failed', ['reason' => $manager['message']]) }}</p>
                @else
                    <p class="mc-text">{{ __($manager['mailed'] ? 'mail_customers.created.manager_mailed' : 'mail_customers.created.manager_link') }}</p>
                    @include('ops.mail-customers._once', ['url' => $manager['url'], 'label' => __('mail_customers.created.link_for', ['address' => $manager['email']])])
                @endif
            </section>
        @endif

        <div class="form-actions">
            <a class="btn btn-primary" href="{{ route('ops.mail-customers.show', $site) }}">{{ __('mail_customers.created.go') }}</a>
        </div>
    </div>
@endsection

@section('scripts')
    <script src="{{ asset('js/mail-customers.js') }}?v={{ filemtime(public_path('js/mail-customers.js')) }}" defer></script>
@endsection
