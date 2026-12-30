@extends('deamon-mcp.legal.layout')

@section('title', 'Demo')

@section('content')
<p>A short recording of the Deamon plugin in ChatGPT on our test website: reading the site overview, setting a photo attached in the chat as a product's cover image, and undoing that change.</p>
<video src="{{ asset('deamon-mcp-media/demo.mp4') }}" poster="{{ asset('deamon-mcp-media/demo-poster.jpg') }}" controls playsinline preload="metadata" width="1568" height="744" style="width:100%;height:auto;border-radius:12px;border:1px solid var(--line)">
    <a href="{{ asset('deamon-mcp-media/demo.mp4') }}">Download the recording (MP4)</a>
</video>
<h2>What you see</h2>
<ol>
    <li>“Give me a short overview of my website” — the assistant reads languages, pages and products.</li>
    <li>A photo is attached in the chat and set as the cover image of the matching product.</li>
    <li>“Undo that change” — the original cover image is restored.</li>
</ol>
@endsection
