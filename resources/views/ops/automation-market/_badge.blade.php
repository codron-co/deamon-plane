@php($tone = ['official' => 'status-active', 'verified' => 'status-ok', 'community' => 'status-warning'][$badge])
<span class="status-chip {{ $tone }}" data-market-badge="{{ $badge }}">{{ __('automation_market.badges.'.$badge) }}</span>
