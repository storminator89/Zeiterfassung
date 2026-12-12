<?php

use App\View\ExistingUi\Copy;
use App\View\ExistingUi\TimeRecordFilter;

require getenv('CHRONO_AUTOLOAD') ?: dirname(__DIR__).'/framework/vendor/autoload.php';
require_once dirname(__DIR__).'/lib/home_projection.php';
require_once dirname(__DIR__).'/lib/time_record_review.php';

function checkFilter(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

$copy = new Copy('de');
$now = new DateTimeImmutable('2026-03-31T22:30:00Z');
$parse = fn(array $query, string $text = '') => TimeRecordFilter::fromRequest($query, $text, $now);
foreach ([
    'today' => ['2026-04-01', '2026-04-01'],
    'week' => ['2026-03-30', '2026-04-05'],
    'month' => ['2026-04-01', '2026-04-30'],
    'previous' => ['2026-03-01', '2026-03-31'],
] as $period => $bounds) {
    $filter = $parse(['period' => $period]);
    checkFilter([$filter->from, $filter->to] === $bounds, 'Berlin range '.$period);
}

$record = [
    'id' => 12, 'user_id' => 3, 'startzeit' => '2026-03-31T22:30:00Z', 'endzeit' => '2026-04-01T04:30:00Z',
    'pause' => 0, 'standort' => 'office', 'beschreibung' => 'Frühdienst', 'absence_kind' => null,
];
$rows = [$record];
for ($id = 11; $id > 0; --$id) {
    $rows[] = ['id' => $id, 'beschreibung' => 'Spätdienst'] + $record;
}
$rows[] = ['id' => 13, 'beschreibung' => 'Urlaub', 'startzeit' => '2026-03-28 09:00:00', 'endzeit' => '2026-03-28 12:00:00'] + $record;
$rows[] = ['id' => 14, 'startzeit' => 'unlesbar'] + $record;
$rows[] = ['id' => 15, 'endzeit' => null] + $record;
$ids = fn(array $query, string $text = '') => array_column($parse($query, $text)->select($rows, $copy), 'id');
checkFilter($ids(['kind' => 'absence']) === [13], 'Legacy absence label');
checkFilter($ids(['kind' => 'open']) === [15], 'Only running work');
checkFilter($ids(['kind' => 'work', 'period' => 'today'], ' BÜRO ') === [...range(12, 1), 15], 'Location, type and UTC rollover');
checkFilter($ids(['period' => 'today'], 'spät') === range(11, 1), 'Match beyond the first page in order');
checkFilter($ids([], 'früh') === [12, 14, 15], 'Undated rows remain searchable');
$review = time_record_review_rows($rows, report_absence_conflicts($rows));
$filtered = $parse(['period' => 'today'], 'früh')->select($review, $copy);
checkFilter(array_column($filtered, 'id') === [12], 'Review evidence survives hidden participants');
$groups = report_time_record_groups($filtered, $rows);
checkFilter($groups[0]['entry_count'] === 1 && $groups[0]['day_entry_count'] === 13, 'Daily context remains complete');

foreach ([
    [['period' => 'custom', 'from' => '2026-02-29', 'to' => '2026-04-10'], ''],
    [['period' => 'custom', 'from' => '2026-04-02', 'to' => '2026-04-01'], ''],
    [['period' => 'custom', 'from' => ['2026-04-01']], ''],
    [['kind' => ['absence']], ''],
    [['period' => 'unknown'], ''],
    [[], str_repeat('a', 101)],
    [[], "abc\x00def"],
] as [$query, $text]) {
    try {
        $parse($query, $text);
        throw new RuntimeException('Invalid filter accepted');
    } catch (InvalidArgumentException) {
    }
}
echo "PASS own record search, Berlin dates, review context, paging and invalid filters\n";
