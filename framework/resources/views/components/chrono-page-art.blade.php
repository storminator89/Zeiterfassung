@props(['name'])

@php
    $illustrations = ['time', 'leave', 'team', 'review', 'terminal', 'settings', 'leave-request', 'booking-edit', 'history-empty', 'requests-empty'];
    if (!in_array($name, $illustrations, true)) {
        throw new \InvalidArgumentException('Unknown Chrono illustration.');
    }
@endphp

<img src="assets/illustrations/ui-{{ $name }}.webp" alt="" width="76" height="76" {{ $attributes->class('chrono-page-illustration') }}>
