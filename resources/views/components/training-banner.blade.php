<div {{ $attributes->merge(['class' => 'unified-training-banner', 'role' => 'status']) }}>
    <style>
        .unified-training-banner { display: flex; align-items: center; justify-content: center; gap: .5rem; padding: .5rem 1rem; background: #fef3c7; color: #78350f; border-bottom: 1px solid #fcd34d; font-size: .875rem; line-height: 1.25rem; font-weight: 500; text-align: center; }
        .dark .unified-training-banner { background: #451a03; color: #fde68a; border-bottom-color: #92400e; }
    </style>
    <span>{{ $text }}</span>
</div>
