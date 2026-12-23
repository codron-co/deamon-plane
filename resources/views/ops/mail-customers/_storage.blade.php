@php
    $percent = \App\Services\MailCustomers\MailCustomerList::usedPercent($customer);
    $used = \App\Services\MailCustomers\MailCustomerList::gigabytes((int) $customer->comail_used_bytes);
@endphp
<div class="mc-usage" title="{{ __('mail_customers.measured_at', ['at' => $customer->comail_usage_at->translatedFormat('d.m.Y H:i')]) }}">
    @if ($percent !== null)
        <span class="mc-bar {{ $percent >= \App\Services\MailCustomers\MailCustomerUsage::FULL_PERCENT ? 'is-full' : '' }}" role="img" aria-label="{{ __('mail_customers.storage_label', ['percent' => $percent]) }}"><span style="width: {{ min(100, $percent) }}%"></span></span>
    @endif
    <span class="mc-usage-text">{{ $used }} / {{ $customer->mailPackage ? \App\Services\MailCustomers\MailCustomerList::gigabytes($customer->mailPackage->storage_mb * 1048576) : '?' }} GB</span>
</div>
