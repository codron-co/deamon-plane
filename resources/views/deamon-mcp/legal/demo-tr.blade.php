@extends('deamon-mcp.legal.layout')

@section('title', 'Tanıtım')

@section('content')
<p>Deamon eklentisinin ChatGPT'de test sitemiz üzerinde kısa kaydı: site özetini okuma, sohbete eklenen fotoğrafı bir ürünün kapak görseli yapma ve bu değişikliği geri alma.</p>
<video src="{{ asset('deamon-mcp-media/demo.mp4') }}" poster="{{ asset('deamon-mcp-media/demo-poster.jpg') }}" controls playsinline preload="metadata" width="1568" height="744" style="width:100%;height:auto;border-radius:12px;border:1px solid var(--line)">
    <a href="{{ asset('deamon-mcp-media/demo.mp4') }}">Kaydı indir (MP4)</a>
</video>
<h2>Kayıtta neler var</h2>
<ol>
    <li>“Sitemin kısa özetini ver”: asistan dilleri, sayfaları ve ürünleri okur.</li>
    <li>Sohbete bir fotoğraf eklenir ve uygun ürünün kapak görseli yapılır.</li>
    <li>“Bu değişikliği geri al”: eski kapak görseli geri gelir.</li>
</ol>
@endsection
