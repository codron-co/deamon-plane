@if ($reasons !== [])
    <dl class="site-fact-list push-reasons">
        @foreach ($reasons as $row)
            <div>
                <dt>{{ __('push_gateway.platforms.'.$row['platform']) }} · {{ __('push_gateway.statuses.'.$row['status']) }}</dt>
                <dd>{{ $row['reason'] !== '' ? $row['reason'] : __('ops.none') }} · {{ number_format($row['total'], 0, ',', '.') }}</dd>
            </div>
        @endforeach
    </dl>
@endif
