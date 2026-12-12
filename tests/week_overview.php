<?php

use App\Chrono\WeekOverview;

require getenv('CHRONO_AUTOLOAD') ?: dirname(__DIR__).'/framework/vendor/autoload.php';
require_once dirname(__DIR__).'/lib/reporting.php';

function checkWeek(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function overview(array $records, string $start = '2026-12-28', ?Closure $plan = null): array
{
    $totals = report_days($records, $invalid, $conflicts);
    return WeekOverview::build(new DateTimeImmutable($start, new DateTimeZone('Europe/Berlin')),
        '2027-01-02', $records, $totals, $conflicts,
        $plan ?? static fn(string $day) => $day < '2027-01-01' ? 450 : 0);
}

$row = static fn(int $id, string $start, ?string $end, int $pause = 0, string $label = 'Arbeit') => [
    'id' => $id, 'user_id' => 6, 'startzeit' => $start, 'endzeit' => $end, 'pause' => $pause, 'beschreibung' => $label,
];
$week = overview([
    $row(1, '2026-12-28 23:00:00', '2026-12-29 01:00:00', 10),
    $row(2, '2026-12-30 09:00:00', '2026-12-30 16:30:00', 0, 'Urlaub'),
    $row(3, '2026-12-31 16:00:00', null),
]);
$days = $week['days'];
checkWeek(count($days) === 7 && array_key_last($days) === '2027-01-03', 'Cross-year ISO week');
checkWeek($week['target'] === 1800 && $week['booked'] === 560, 'Count only completed minutes and credits');
checkWeek($days['2026-12-28']['booked'] === 110 && $days['2026-12-29']['empty'], 'Night shift counts once by start date');
checkWeek($days['2026-12-30']['absence'] && !$days['2026-12-30']['empty'], 'Approved absence credit');
checkWeek($days['2026-12-31']['open'] && !$days['2026-12-31']['empty'], 'Open is distinct from missing');
checkWeek(!$days['2027-01-01']['empty'], 'No missing-entry alert on holidays');
$unknown = overview([], plan: static fn($day) => $day === '2026-12-30' ? null : 360);
checkWeek($unknown['target'] === null && !$unknown['days']['2026-12-30']['empty'], 'Do not invent missing targets');
checkWeek(!$unknown['days']['2027-01-02']['empty'] && !$unknown['days']['2027-01-03']['empty'], 'No current or future alerts');

$collision = overview([
    $row(4, '2026-12-27 21:00:00', '2026-12-28 02:00:00'),
    $row(5, '2026-12-28 01:00:00', '2026-12-28 04:00:00'),
]);
checkWeek($collision['booked'] === null && $collision['days']['2026-12-28']['review'], 'Overlap from preceding week');
$bad = overview([$row(6, '2026-12-29 12:00:00', '2026-12-29 11:00:00')]);
checkWeek($bad['booked'] === null && $bad['days']['2026-12-29']['review'] && !$bad['days']['2026-12-28']['review'], 'Invalid end scoped by start');
$bad = overview([$row(7, 'unlesbar', null)]);
checkWeek(count(array_filter($bad['days'], static fn($day) => $day['review'])) === 7, 'Unreadable start cannot be dated');
$dst = overview([$row(8, '2026-03-29 01:00:00', '2026-03-29 04:00:00')], '2026-03-23');
checkWeek($dst['booked'] === 120, 'Use elapsed time across the daylight saving transition');
$dst = overview([$row(9, '2026-10-25 02:05:00', '2026-10-25 04:00:00')], '2026-10-19');
checkWeek($dst['booked'] === null && $dst['days']['2026-10-25']['review'], 'Ambiguous local start needs review');
echo "PASS week overview, cross-year, credits, target, overlap and clock changes\n";
