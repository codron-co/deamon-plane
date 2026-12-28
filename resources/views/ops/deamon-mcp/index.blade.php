@extends('layouts.ops')

@section('title', __('deamon_mcp.title'))

@section('content')
    <p class="page-lede">{{ __('deamon_mcp.lede') }}</p>

    <div class="ops-mail-state-row">
        <span class="ops-mail-state-title">{{ __('deamon_mcp.endpoint') }}</span>
        <code>{{ $endpoint }}</code>
    </div>

    <article class="site-card">
        <h2>{{ __('deamon_mcp.connections.title') }}</h2>
        @if ($connections->isEmpty())
            <p class="site-note">{{ __('deamon_mcp.connections.none') }}</p>
        @else
            <div class="ops-table-wrap">
                <table class="ops-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('deamon_mcp.connections.site') }}</th>
                            <th scope="col">{{ __('deamon_mcp.connections.app') }}</th>
                            <th scope="col">{{ __('deamon_mcp.connections.created') }}</th>
                            <th scope="col">{{ __('deamon_mcp.connections.last_used') }}</th>
                            <th scope="col">{{ __('deamon_mcp.connections.status') }}</th>
                            <th scope="col"><span class="visually-hidden">{{ __('deamon_mcp.connections.revoke') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($connections as $connection)
                            @php
                                $tone = match ($connection->status) {
                                    'active' => 'status-active',
                                    'broken' => 'status-warning',
                                    default => 'status-stopped',
                                };
                                $redirectHost = parse_url((string) ($connection->client?->redirect_uris[0] ?? ''), PHP_URL_HOST);
                            @endphp
                            <tr>
                                <td>
                                    @if ($connection->site)
                                        <a href="{{ route('ops.sites.show', $connection->site) }}">{{ $connection->site->name }}</a>
                                        <span class="muted">{{ $connection->site->primary_domain }}</span>
                                    @endif
                                </td>
                                <td>{{ $connection->client?->name }} <span class="muted">{{ $redirectHost }}</span></td>
                                <td class="is-secondary" title="{{ $connection->created_at?->format('Y-m-d H:i') }}">{{ $connection->created_at?->diffForHumans() }}</td>
                                <td title="{{ $connection->last_used_at?->format('Y-m-d H:i') }}">{{ $connection->last_used_at?->diffForHumans() ?? __('deamon_mcp.connections.never') }}</td>
                                <td>
                                    <span class="status-chip {{ $tone }}">{{ __('deamon_mcp.connections.states.'.$connection->status) }}</span>
                                    @if ($connection->status_reason)
                                        <span class="muted">{{ $connection->status_reason }}</span>
                                    @endif
                                </td>
                                <td class="ops-table-actions">
                                    @if ($connection->status === 'active')
                                        <form method="POST" action="{{ route('ops.deamon-mcp.revoke', $connection->id) }}"
                                            data-confirm="{{ __('deamon_mcp.connections.revoke_confirm') }}"
                                            data-confirm-title="{{ __('deamon_mcp.connections.revoke') }}"
                                            data-confirm-label="{{ __('deamon_mcp.connections.revoke') }}"
                                            data-confirm-danger="true">
                                            @csrf
                                            <button type="submit" class="btn btn-ghost btn-sm">{{ __('deamon_mcp.connections.revoke') }}</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </article>

    <form method="POST" action="{{ route('ops.deamon-mcp.settings') }}" class="ops-form ops-form-stack">
        @csrf
        @method('PUT')

        @if ($errors->any())
            <ul class="ops-alert-list" role="alert">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        <article class="site-card">
            <h2>{{ __('deamon_mcp.settings.title') }}</h2>
            <div class="field">
                <label class="field-label" for="deamon-mcp-base">{{ __('deamon_mcp.settings.base_url') }}</label>
                <p class="field-hint">{{ __('deamon_mcp.settings.base_url_hint') }}</p>
                <input id="deamon-mcp-base" class="field-input" type="url" name="public_base_url"
                    value="{{ old('public_base_url', $settings->public_base_url) }}" placeholder="https://mcp.codron.co/deamon"
                    autocomplete="off" @disabled(! $canEdit)>
            </div>
            <div class="field">
                <label class="field-label" for="deamon-mcp-challenge">{{ __('deamon_mcp.settings.challenge') }}</label>
                <p class="field-hint">{{ __('deamon_mcp.settings.challenge_hint') }}</p>
                <textarea id="deamon-mcp-challenge" class="field-input" name="openai_challenge_tokens" rows="3"
                    spellcheck="false" autocomplete="off" @disabled(! $canEdit)>{{ old('openai_challenge_tokens', $tokenLines) }}</textarea>
            </div>
            <div class="field">
                <label class="field-label" for="deamon-mcp-redirects">{{ __('deamon_mcp.settings.redirects') }}</label>
                <p class="field-hint">{{ __('deamon_mcp.settings.redirects_hint', ['known' => implode(', ', $knownRedirects)]) }}</p>
                <textarea id="deamon-mcp-redirects" class="field-input" name="extra_redirect_uris" rows="3"
                    spellcheck="false" autocomplete="off" placeholder="https://platform.openai.com/…" @disabled(! $canEdit)>{{ old('extra_redirect_uris', $redirectLines) }}</textarea>
            </div>
        </article>

        @if ($canEdit)
            <button type="submit" class="btn btn-primary">{{ __('deamon_mcp.settings.save') }}</button>
        @else
            <p class="field-hint">{{ __('ops.super_admin_only') }}</p>
        @endif
    </form>
@endsection
