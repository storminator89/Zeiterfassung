@props(['art', 'message'])

<div class="chrono-empty-state">
    <x-chrono-page-art :name="$art" class="chrono-empty-state-art" loading="lazy" />
    <div>
        <p role="status">{{ $message }}</p>
        {{ $slot }}
    </div>
</div>
