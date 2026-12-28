@foreach($sources as $source => $text)
    <div class="sources"><div class="source-heading"><h3>{{ $source }}</h3><span class="eyebrow">Untrusted source</span></div><pre data-json-source>{{ $text }}</pre></div>
@endforeach
