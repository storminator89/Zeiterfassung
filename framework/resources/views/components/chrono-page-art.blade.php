@props(['name'])

@php
    $illustrations = ['time', 'leave', 'team', 'review', 'terminal', 'settings'];
    if (!in_array($name, $illustrations, true)) {
        throw new \InvalidArgumentException('Unknown Chrono illustration.');
    }
@endphp

<img src="assets/illustrations/ui-{{ $name }}.webp" alt="" width="76" height="76" class="chrono-page-illustration">
