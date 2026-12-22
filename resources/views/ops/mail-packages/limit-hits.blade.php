@extends('layouts.ops')

@section('title', __('comail.limit_hits.title'))

@section('breadcrumbs')
    <a href="{{ route('ops.mail-packages.index') }}">{{ __('comail.packages.title') }}</a>
    <span aria-hidden="true">/</span>
    <span>{{ __('comail.limit_hits.title') }}</span>
@endsection

@section('content')
    <p class="page-lede">{{ __('comail.limit_hits.lede') }}</p>

    @if ($hits->isEmpty())
        <p class="muted" data-comail-limit-hits-empty>{{ __('comail.limit_hits.empty') }}</p>
    @else
        <div class="sites-table-wrap">
            <table class="ops-table" data-comail-limit-hits>
                <thead>
                    <tr>
                        <th>{{ __('comail.limit_hits.columns.domain') }}</th>
                        <th>{{ __('comail.limit_hits.columns.site') }}</th>
                        <th>{{ __('comail.limit_hits.columns.package') }}</th>
                        <th>{{ __('comail.limit_hits.columns.limit') }}</th>
                        <th>{{ __('comail.limit_hits.columns.day') }}</th>
                        <th>{{ __('comail.limit_hits.columns.week') }}</th>
                        <th>{{ __('comail.limit_hits.columns.last_at') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($hits as $hit)
                        @php
                            $site = $hit['row']?->site;
                            $package = $site ? \App\Models\MailPackage::forSite($site) : null;
                            $href = $site ? route('ops.sites.show', $site).'#site-comail' : null;
                        @endphp
                        <tr data-limit-hit="{{ $hit['domain'] }}" @if ($href) data-href="{{ $href }}" tabindex="0" @endif>
                            <td>
                                @if ($href)
                                    <a class="site-name" href="{{ $href }}">{{ $hit['domain'] }}</a>
                                @else
                                    {{ $hit['domain'] }}
                                @endif
                            </td>
                            <td @class(['muted' => ! $site])>{{ $site?->name ?? __('comail.limit_hits.no_site') }}</td>
                            <td>{{ $package?->name ?? __('ops.none') }}</td>
                            <td>{{ $package ? $limits->effective($hit['row'], $package) : __('ops.none') }}</td>
                            <td data-hits-day>{{ $hit['day'] }}</td>
                            <td data-hits-week>{{ $hit['week'] }}</td>
                            <td class="muted">{{ $hit['last_at']->format('Y-m-d H:i') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <p class="site-note">{{ $lastReadAt ? __('comail.limit_hits.read_at', ['time' => $lastReadAt->format('Y-m-d H:i')]) : __('comail.limit_hits.read_never') }}</p>
@endsection
