<div class="sources" data-custom-sources data-dataset="{{ $annotation->dataset }}" data-sample-key="{{ $annotation->sample_key }}">
    @php($state = json_decode($sources['state'], true, flags: JSON_THROW_ON_ERROR))
    <p>{{ $state['summary'] }}</p>
    <ul>@foreach($state['candidates'] as $candidate)<li>{{ $candidate }}</li>@endforeach</ul>
</div>
