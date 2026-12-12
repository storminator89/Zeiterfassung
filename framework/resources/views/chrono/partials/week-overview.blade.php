@php
    $first = $dashboard->range['start'];
    $last = $dashboard->range['end']->modify('-1 day');
    $weekdays = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
    $hours = static fn (?int $minutes) => $minutes === null ? '—' : sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
@endphp
<div class="chrono-week-summary">
    <div class="chrono-week-heading">
        <h2>KW {{ $first->format('W') }} <span>{{ $first->format('d.m.') }} – {{ $last->format('d.m.Y') }}</span></h2>
        <div class="chrono-week-amounts">
            <span>Gebucht <strong>{{ $weekOverview['booked'] === null ? 'Prüfen' : $hours($weekOverview['booked']) }}</strong></span>
            <span>Soll <strong>{{ $hours($weekOverview['target']) }}</strong></span>
            <x-chrono-help label="Wie wird die Woche berechnet?"><p>Abgeschlossene Zeiten und Gutschriften zählen zum Berliner Starttag. Ein Tag ohne Eintrag zeigt nur das geplante Soll.</p></x-chrono-help>
        </div>
    </div>
    <div class="chrono-day-grid">
        @foreach ($weekOverview['days'] as $date => $day)
            @php
                $state = match (true) {
                    $day['review'] => 'Prüfen',
                    $day['open'] => 'Offen',
                    $day['empty'] => 'Ohne Eintrag',
                    $day['absence'] => 'Gutschrift',
                    $day['booked'] !== null => 'Gebucht',
                    $day['target'] === null => 'Kein Sollwert',
                    $day['target'] === 0 => 'Frei',
                    default => 'Geplant',
                };
                $url = 'attendance.php?record_day='.$date.'#record-search';
            @endphp
            <a href="{{ $url }}" @class(['chrono-day-tile', 'needs-review' => $day['review'] || $day['empty'], 'is-open' => $day['open'], 'has-credit' => $day['absence']])
               @if ($date === $weekOverview['today']) aria-current="date" @endif>
                <span class="chrono-day-date">{{ $weekdays[$loop->index] }} <time datetime="{{ $date }}">{{ substr($date, 8, 2) }}.{{ substr($date, 5, 2) }}.</time></span>
                <strong>{{ $hours($day['booked']) }}</strong>
                <span class="chrono-day-target">Soll {{ $hours($day['target']) }}</span>
                <span class="chrono-day-state">{{ $state }}</span>
            </a>
        @endforeach
    </div>
</div>
