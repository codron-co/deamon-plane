@if ($opsUser?->avatarUrl())
    <img class="shell-avatar shell-avatar--{{ $shape }}" src="{{ $opsUser->avatarUrl() }}" alt="">
@else
    <span class="shell-avatar shell-avatar--{{ $shape }}" aria-hidden="true">{{ $opsUser?->initials() ?? '?' }}</span>
@endif
