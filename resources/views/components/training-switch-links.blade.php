@foreach ($links as $link)
    <a {{ $attributes->merge(['href' => $link['url'], 'data-unified-training-switch' => '']) }}>{{ $link['label'] }}</a>
@endforeach
