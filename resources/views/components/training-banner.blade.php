@php($attributes ??= new \Illuminate\View\ComponentAttributeBag())
<div {{ $attributes->merge(['class' => 'unified-training-banner'.($top ?? false ? ' unified-training-banner--top' : ''), 'role' => 'status', 'data-unified-training-banner' => '']) }}>
    <style>
        .unified-training-banner { box-sizing: border-box; display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: .25rem .75rem; width: 100%; padding: .375rem 1rem; background: #fef3c7; color: #78350f; border-bottom: 1px solid #fcd34d; font-family: inherit; font-size: .8125rem; line-height: 1.25rem; font-weight: 500; text-align: center; }
        .unified-training-banner__switch { flex-shrink: 0; display: inline-block; padding: .125rem .625rem; border: 1px solid #d97706; border-radius: .25rem; background: #fff; color: #78350f; font-size: .75rem; line-height: 1.125rem; font-weight: 600; text-decoration: none; white-space: nowrap; }
        .unified-training-banner__switch:hover { background: #fffbeb; }
        .unified-training-banner__switch:focus-visible { outline: 2px solid #b45309; outline-offset: 2px; }
        .unified-training-banner--top { position: fixed; top: 0; left: 0; right: 0; z-index: 2147483000; }
        .unified-training-banner--top.is-placed { position: relative; top: auto; left: auto; right: auto; z-index: auto; flex-shrink: 0; }
        .dark .unified-training-banner { background: #451a03; color: #fde68a; border-bottom-color: #92400e; }
        .dark .unified-training-banner__switch { background: #78350f; color: #fef3c7; border-color: #b45309; }
        .dark .unified-training-banner__switch:hover { background: #92400e; }
        @media print { .unified-training-banner--top { position: static; } }
    </style>
    <span>{{ $text }}</span>
    @if ($liveUrl ?? null)
        <a class="unified-training-banner__switch" href="{{ $liveUrl }}">{{ $liveLabel ?? 'Switch to Live' }}</a>
    @endif
</div>
<script @if ($nonce ?? null) nonce="{{ $nonce }}" @endif>
(function () {
    var banner = document.currentScript && document.currentScript.previousElementSibling;
    if (!banner || !banner.hasAttribute('data-unified-training-banner') || !document.body) { return; }
    var root = document.documentElement;
    var top = banner.classList.contains('unified-training-banner--top');
    if (top) {
        document.querySelectorAll('.unified-training-banner--top.is-placed').forEach(function (old) { if (old !== banner) { old.remove(); } });
        document.body.insertBefore(banner, document.body.firstChild);
        banner.classList.add('is-placed');
    }
    root.setAttribute('data-unified-training', '');
    var timer = null;
    // A top bar pinned to the top of the window (position: fixed) would sit
    // on the banner; move it down by the banner's height, keeping its own
    // offset. Full-height layers (drawers, scrims) are left alone.
    var unpin = function () {
        var rect = banner.getBoundingClientRect();
        if (rect.bottom <= 0 || !document.elementsFromPoint) { return; }
        var y = Math.max(rect.top, 0) + (rect.bottom - Math.max(rect.top, 0)) / 2;
        [8, window.innerWidth / 2, window.innerWidth - 8].forEach(function (x) {
            var stack = document.elementsFromPoint(x, y);
            for (var i = 0; i < stack.length; i++) {
                var el = stack[i];
                if (el === banner || banner.contains(el)) { return; }
                if (el === root || el === document.body) { continue; }
                for (var node = el; node && node !== document.body; node = node.parentElement) {
                    var style = getComputedStyle(node);
                    if (style.position !== 'fixed') { continue; }
                    var box = node.getBoundingClientRect();
                    if (node.hasAttribute('data-unified-training-offset') || box.height > window.innerHeight * 0.4) { break; }
                    var offset = parseFloat(style.top) || 0;
                    node.setAttribute('data-unified-training-offset', String(offset));
                    node.style.setProperty('top', 'calc(var(--unified-training-banner-height, 0px) + ' + offset + 'px)');
                    break;
                }
            }
        });
    };
    var measure = function () {
        root.style.setProperty('--unified-training-banner-height', banner.offsetHeight + 'px');
        if (top) { clearTimeout(timer); timer = setTimeout(unpin, 150); }
    };
    measure();
    if (window.ResizeObserver) { new ResizeObserver(measure).observe(banner); }
    window.addEventListener('resize', measure);
    window.addEventListener('load', measure);
    if (top && window.MutationObserver) { new MutationObserver(function () { clearTimeout(timer); timer = setTimeout(unpin, 250); }).observe(document.body, { childList: true, subtree: true }); }
})();
</script>
