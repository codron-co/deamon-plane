@extends('layouts.ops')

@section('title', __('comail.mailboxes.page_title'))

@section('content')
    <p class="page-lede">{{ __('comail.mailboxes.page_lede') }}</p>

    @unless ($hasServer)
        <p class="muted" data-comail-no-server>{{ __('comail.site.no_server') }}</p>
    @else
        @if ($revealed !== [])
            @php
                $lines = array_map(static fn (array $row): string => $row['address']."\t".$row['password'], $revealed);
                $csv = "address,password\n".implode("\n", array_map(static fn (array $row): string => $row['address'].','.$row['password'], $revealed))."\n";
            @endphp
            <section class="ops-panel comail-revealed" data-comail-revealed aria-labelledby="comail-revealed-title">
                <h2 id="comail-revealed-title">{{ __('comail.mailboxes.revealed.title') }}</h2>
                <p>{{ __('comail.mailboxes.revealed.lede') }}</p>
                <div class="sites-table-wrap">
                    <table class="ops-table">
                        <thead>
                            <tr>
                                <th>{{ __('comail.mailboxes.columns.address') }}</th>
                                <th>{{ __('comail.mailboxes.revealed.password') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($revealed as $row)
                                <tr>
                                    <td>{{ $row['address'] }}</td>
                                    <td><code data-comail-revealed-password>{{ $row['password'] }}</code></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="form-actions">
                    <button type="button" class="btn btn-secondary btn-sm" data-copy-value="{{ implode("\n", $lines) }}" data-copied-label="{{ __('comail.mailboxes.revealed.copied') }}">{{ __('comail.mailboxes.revealed.copy_all') }}</button>
                    <a class="btn btn-ghost btn-sm" download="comail-sifreler.csv" href="data:text/csv;charset=utf-8,{{ rawurlencode($csv) }}">{{ __('comail.mailboxes.revealed.download') }}</a>
                </div>
            </section>
        @endif

        <div data-ops-list>
            <form method="GET" action="{{ route('ops.comail.mailboxes') }}" class="ops-list-toolbar comail-mailbox-filters" role="search" data-ops-list-toolbar>
                <label class="ops-search">
                    <span class="visually-hidden">{{ __('comail.mailboxes.search_label') }}</span>
                    <input type="search" name="q" value="{{ $query }}" placeholder="{{ __('comail.mailboxes.search_placeholder') }}" autocomplete="off" maxlength="320">
                </label>
                <label>
                    <span class="visually-hidden">{{ __('comail.mailboxes.filters.domain') }}</span>
                    <select name="domain" class="field-input" data-ops-list-filter>
                        <option value="">{{ __('comail.mailboxes.filters.all_domains') }}</option>
                        @foreach ($domains as $option)
                            <option value="{{ $option }}" @selected($option === $domain)>{{ $option }}</option>
                        @endforeach
                    </select>
                </label>
                <label>
                    <span class="visually-hidden">{{ __('comail.mailboxes.filters.scope') }}</span>
                    <select name="site" class="field-input" data-ops-list-filter>
                        <option value="">{{ __('comail.mailboxes.filters.scope_all') }}</option>
                        <option value="linked" @selected($scope === 'linked')>{{ __('comail.mailboxes.filters.scope_linked') }}</option>
                        <option value="none" @selected($scope === 'none')>{{ __('comail.mailboxes.filters.scope_none') }}</option>
                    </select>
                </label>
            </form>

            <div class="ops-list-region" data-ops-list-region>
                @include('ops.comail._mailboxes-region')
            </div>
        </div>
    @endunless
@endsection
