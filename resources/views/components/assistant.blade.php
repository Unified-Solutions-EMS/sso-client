@if (! empty($training))
@include('sso::components.training-banner', ['attributes' => new \Illuminate\View\ComponentAttributeBag()] + $training)
@endif
<script src="{{ $src }}" defer data-unified-assistant='@json($settings, JSON_UNESCAPED_SLASHES | JSON_HEX_APOS | JSON_HEX_TAG | JSON_HEX_AMP)'></script>
