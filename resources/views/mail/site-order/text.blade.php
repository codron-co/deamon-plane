Merhaba {!! $m['name'] !!},

{!! implode("\n\n", $m['paragraphs']) !!}

{!! $m['button'] !!}:
{!! $m['url'] !!}

@if ($m['note'])
{!! $m['note'] !!}

@endif
{!! $m['brand'] !!}@if ($m['supportEmail']) · {!! $m['supportEmail'] !!}@endif

