<?php

use App\Chrono\ContractPreviewInput;
use App\Chrono\ContractTimePreview;
use App\Chrono\ContractAccountSchema;
use App\Chrono\ContractBalanceSchema;

if (PHP_SAPI !== 'cli' || $argc !== 1) { exit(2); }

$root = dirname(__DIR__);
require $root.'/framework/vendor/autoload.php';
require $root.'/lib/attendance.php';
require $root.'/lib/practice.php';
$db = new Pdo\Sqlite('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$mapping = json_decode(file_get_contents($root.'/docs/framework/schema-map.json'), true, 512, JSON_THROW_ON_ERROR);
(require $root.'/framework/database/fixtures/vacation_workflow_v7.php')($db, $mapping);
practice_connection($db);
$GLOBALS['audit_actor'] = 'fixture';
$GLOBALS['audit_reason'] = 'Synthetic contractual preview';
foreach ([1 => 'employee', 2 => 'other'] as $id => $username) {
    att_exec($db, 'INSERT INTO users(id,username,email,password,role,regelarbeitszeit,account_status,auth_generation) VALUES(?,?,?,?,?,6,?,1)',
        [$id, $username, $username.'@example.invalid', 'synthetic-password-fingerprint', 'user', 'active']);
}

function check(bool $passed, string $test): void
{
    if (!$passed) {
        throw new RuntimeException($test);
    }
    echo "PASS $test\n";
}

function entry(PDO $db, int $owner, string $start, ?string $end, int $pause = 0, ?string $kind = null, ?int $minutes = null): int
{
    att_exec($db, 'INSERT INTO zeiterfassung(user_id,startzeit,endzeit,pause,beschreibung,standort,absence_kind,planned_minutes) VALUES(?,?,?,?,?,\'\',?,?)',
        [$owner, $start, $end, $pause, $kind ?? '', $kind, $minutes]);
    return (int) $db->lastInsertId();
}

function preview(PDO $db, string $month, string $from, string $through = '', string $opening = '00:00',
    string $now = '2026-03-01T12:00:00+01:00', bool $automatic = false): array
{
    $input = ContractPreviewInput::from(['month' => $month, 'employed_from' => $from, 'employed_through' => $through, 'opening' => $opening]);
    $db->beginTransaction();
    try {
        $before = $db->query('SELECT total_changes()')->fetchColumn();
        $result = ContractTimePreview::fromSnapshot($db, 1, $input, new DateTimeImmutable($now), $automatic);
        if ($db->query('SELECT total_changes()')->fetchColumn() !== $before) {
            throw new RuntimeException('The preview wrote to the snapshot.');
        }
        $result['days'] = array_column($result['days'], null, 'date');
        return $result;
    } finally {
        $db->rollBack();
    }
}

$db->exec("INSERT INTO Feiertage(datum,name) VALUES('2026-01-15','Synthetic holiday')");
$db->exec("INSERT INTO work_models(user_id,valid_from,minutes_json,reason,created_by,created_at)
VALUES(1,'2026-01-16','[300,300,300,300,300,0,0]','Synthetic effective model',1,1)");
$working = entry($db, 1, '2026-01-14 08:00:00', '2026-01-14 15:00:00', 30);
entry($db, 1, '2026-01-16 00:00:00', '2026-01-16 04:00:00', 0, 'Krankheit', 240);
entry($db, 1, '2026-01-13 08:00:00', '2026-01-13 17:00:00');
entry($db, 1, '2026-01-20 08:00:00', '2026-01-20 17:00:00');
entry($db, 2, '2026-01-19 08:00:00', '2026-01-19 17:00:00');
$db->exec("INSERT INTO vacation_requests(user_id,start_date,end_date,state,revision,created_at,updated_at)
VALUES(2,'2026-01-19','2026-01-19','pending',1,1,1)");
$baseline = preview($db, '2026-01', '2026-01-14', '2026-01-19', '-01:30');
check(array_keys($baseline['days']) === ['2026-01-14', '2026-01-15', '2026-01-16', '2026-01-17', '2026-01-18', '2026-01-19']
    && $baseline['totals'] === ['target' => 960, 'work' => 390, 'credit' => 240] && $baseline['balance'] === -420
    && $baseline['days']['2026-01-15']['target'] === 0 && $baseline['days']['2026-01-19']['delta'] === -300
    && $baseline['days']['2026-01-19']['state'] === 'missing', 'Employment dates, effective part-time, holiday, recorded credit, opening balance and missing day with no foreign data');

$original = att_one($db, 'SELECT * FROM zeiterfassung WHERE id=?', [$working]);
att_exec($db, 'INSERT INTO time_adjustments(user_id,record_id,proposed_start,proposed_end,proposed_pause,reason,original_json,created_at,cancel) VALUES(?,?,?,?,?,?,?,?,0)',
    [1, $working, booking_time('2026-01-14 08:00:00'), booking_time('2026-01-14 15:30:00'), 30, 'Synthetic correction', json_encode($original), 1]);
$pending = preview($db, '2026-01', '2026-01-14', '2026-01-19');
check($pending['totals'] === null && $pending['balance'] === null && $pending['days']['2026-01-14']['issues'] === ['pending_correction'],
    'Contested work does not produce a balance');
att_exec($db, "UPDATE zeiterfassung SET endzeit='2026-01-14 15:30:00' WHERE id=?", [$working]);
$db->exec("UPDATE time_adjustments SET status='approved' WHERE user_id=1");
$approved = preview($db, '2026-01', '2026-01-14', '2026-01-19', '-01:30');
check($approved['totals']['work'] === 420 && $approved['balance'] === -390, 'Approved correction counts the effective booking once');

$db->exec("INSERT INTO vacation_requests(user_id,start_date,end_date,state,revision,created_at,updated_at)
VALUES(1,'2026-01-19','2026-01-19','pending',1,1,1)");
$pendingLeave = preview($db, '2026-01', '2026-01-18', '2026-01-19');
check($pendingLeave['balance'] === null && $pendingLeave['days']['2026-01-19']['issues'] === ['pending_leave'], 'Own pending leave is shown for past days');
$currentDay = preview($db, '2026-01', '2026-01-18', '2026-01-20', now: '2026-01-18T23:30:00Z');
check($currentDay['totals'] === ['target' => 0, 'work' => 0, 'credit' => 0]
    && $currentDay['days']['2026-01-19']['state'] === 'planned' && $currentDay['days']['2026-01-20']['work'] === null,
    'The Berlin clock excludes today and future actuals and undecided requests');
check(preview($db, '2026-02', '2026-03-01')['days'] === [], 'Month outside employment has no preview balance days');

$overnight = entry($db, 1, '2026-01-31 23:58:50', '2026-02-01 00:01:55', 1);
att_exec($db, 'INSERT INTO work_sessions(id,user_id,record_id,started_at,ended_at) VALUES(1,1,?,?,?)',
    [$overnight, booking_time('2026-01-31 23:58:50'), booking_time('2026-02-01 00:01:55')]);
att_exec($db, 'INSERT INTO break_intervals(session_id,started_at,ended_at) VALUES(1,?,?)',
    [booking_time('2026-01-31 23:59:55'), booking_time('2026-02-01 00:01:50')]);
$left = preview($db, '2026-01', '2026-01-31');
$right = preview($db, '2026-02', '2026-02-01', '2026-02-01');
check($left['totals']['work'] === 1 && $right['totals']['work'] === 1, 'Actual break and whole booking minutes survive the month boundary');

$aggregate = entry($db, 1, '2026-02-02 23:30:00', '2026-02-03 02:00:00', 30);
$undated = preview($db, '2026-02', '2026-02-02', '2026-02-03');
check($undated['balance'] === null && $undated['unresolved'] === 2
    && $undated['days']['2026-02-03']['issues'] === ['unallocated_pause'], 'Only aggregate overnight pause leaves both days unresolved');
att_exec($db, 'DELETE FROM zeiterfassung WHERE id=?', [$aggregate]);

entry($db, 1, '2026-03-28T23:30:00+01:00', '2026-03-29T04:30:00+02:00');
$dst = preview($db, '2026-03', '2026-03-28', '2026-03-29', now: '2026-04-01T00:00:00+02:00');
check($dst['days']['2026-03-28']['work'] === 30 && $dst['days']['2026-03-29']['work'] === 210, 'Spring clock change uses elapsed instants within local days');

entry($db, 1, '2026-02-05 08:00:00', '2026-02-05 09:00:00');
entry($db, 1, '2026-02-05 09:00:00', '2026-02-05 10:00:00');
check(preview($db, '2026-02', '2026-02-05', '2026-02-05')['totals']['work'] === 120, 'Adjacent work intervals are legal');
entry($db, 1, '2026-02-05 08:30:00', '2026-02-05 09:30:00');
check(preview($db, '2026-02', '2026-02-05', '2026-02-05')['days']['2026-02-05']['issues'] === ['overlap'], 'Overlapping work leaves the balance unresolved');
$futureEnd = entry($db, 1, '2026-02-27 21:00:00', '2026-03-01 20:00:00');
check(preview($db, '2026-02', '2026-02-27', '2026-02-28')['days']['2026-02-27']['issues'] === ['invalid_record'],
    'Work with a recorded future end cannot become a completed actual');
att_exec($db, 'DELETE FROM zeiterfassung WHERE id=?', [$futureEnd]);
entry($db, 1, '2026-01-30 20:00:00', null);
check(in_array('open_record', preview($db, '2026-02', '2026-02-01', '2026-02-01')['days']['2026-02-01']['issues'], true),
    'An open booking from an earlier month is visible');

$db->exec("INSERT INTO work_models(user_id,valid_from,minutes_json,reason,created_by,created_at)
VALUES(1,'2026-04-01','[null]','Synthetic corrupt import',1,1)");
$badModel = preview($db, '2026-04', '2026-04-01', '2026-04-01', now: '2026-04-03T00:00:00+02:00');
check($badModel['days']['2026-04-01']['target'] === null && in_array('model', $badModel['days']['2026-04-01']['issues'], true),
    'Malformed stored plan is never silently zero');

foreach ([['month' => '2026-13'], ['employed_from' => '2026-02-29'], ['employed_through' => '2025-01-01'],
    ['opening' => '12:60'], ['opening' => ['02:00']]] as $invalid) {
    try {
        ContractPreviewInput::from($invalid + ['month' => '2026-02', 'employed_from' => '2026-01-01', 'opening' => '+02:00']);
        throw new RuntimeException('Invalid preview criteria were accepted.');
    } catch (InvalidArgumentException) {
    }
}
check(true, 'Input accepts only explicit valid dates and a whole-minute opening balance');

$db = new Pdo\Sqlite('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
(require $root.'/framework/database/fixtures/vacation_workflow_v7.php')($db, $mapping);
practice_connection($db);
foreach ([...ContractAccountSchema::createStatements(), ...ContractBalanceSchema::createStatements()] as $statement) {
    $db->exec($statement);
}
foreach ([1 => 'employee', 2 => 'other', 3 => 'admin'] as $id => $username) {
    att_exec($db, 'INSERT INTO users(id,username,email,password,role,regelarbeitszeit,account_status,auth_generation) VALUES(?,?,?,?,?,6,?,1)',
        [$id, $username, $username.'@example.invalid', 'synthetic-password-fingerprint', $id === 3 ? 'admin' : 'user', 'active']);
}
foreach ([1, 2] as $user) {
    att_exec($db, "INSERT INTO contract_account_terms(user_id,revision,employed_from,employed_through,opening_on,opening_minutes,reason,actor_id,occurred_at,command_id)
        VALUES(?,1,'2026-01-30','2026-02-03','2026-01-30',120,'Fixture opening',3,1,?)", [$user, str_repeat((string)$user, 32)]);
}
entry($db, 1, '2026-01-30 08:00:00', '2026-01-30 13:30:00');
entry($db, 1, '2026-01-31 23:30:00', '2026-02-01 01:30:00');
entry($db, 1, '2026-02-03 00:00:00', '2026-02-03 04:00:00', 0, 'Krankheit', 240);
entry($db, 2, '2026-01-30 08:00:00', '2026-01-30 20:00:00');
$db->exec("INSERT INTO Feiertage(datum,name) VALUES('2026-02-02','Synthetic holiday')");
$db->exec("INSERT INTO work_models(user_id,valid_from,minutes_json,reason,created_by,created_at)
VALUES(1,'2026-02-03','[300,300,300,300,300,0,0]','Synthetic effective model',3,1)");
foreach ([[1, '2026-01-30', 45, 'a'], [1, '2026-02-02', -15, 'b'], [2, '2026-01-30', 900, 'c']] as [$owner, $date, $minutes, $key]) {
    att_exec($db, 'INSERT INTO contract_balance_entries(user_id,terms_revision,effective_on,delta_minutes,reason,actor_id,occurred_at,command_id)
        VALUES(?,1,?,?,?,3,1,?)', [$owner, $date, $minutes, 'Fixture dated adjustment', str_repeat($key, 32)]);
}
$january = preview($db, '2026-01', '2026-01-30', '2026-02-03', '02:00', automatic: true);
$february = preview($db, '2026-02', '2026-01-30', '2026-02-03', '02:00', automatic: true);
check($january['balance'] === 165 && $february['opening'] === 165 && $february['balance'] === 180
    && $february['totals'] === ['target'=>300, 'work'=>90, 'credit'=>240, 'balance_adjustment'=>-15]
    && $february['days']['2026-02-02']['delta'] === -15, 'Month carry includes each owner-only effective adjustment and splits overnight work exactly once');
$manual = preview($db, '2026-02', '2026-01-30', '2026-02-03', '02:00');
check($manual['opening'] === 120 && $manual['balance'] === 150 && !isset($manual['totals']['balance_adjustment']),
    'Manual what-if calculation keeps its explicit opening balance and original scope');
$partial = preview($db, '2026-02', '2026-01-30', '2026-02-03', '02:00', now: '2026-02-01T12:00:00+01:00', automatic: true);
check($partial['opening'] === 165 && $partial['assessed'] === 0 && $partial['balance'] === null
    && $partial['days']['2026-02-02']['balance_adjustment'] === null, 'Current and future days never include adjustments or provisional actuals');
check(preview($db, '2025-12', '2026-01-30', '2026-02-03', automatic: true)['outside_account']
    && preview($db, '2026-03', '2026-01-30', '2026-02-03', automatic: true)['outside_account'],
    'Months outside the admitted employment period never extrapolate balances');

att_exec($db, 'INSERT INTO time_adjustments(user_id,proposed_start,proposed_end,proposed_pause,reason,created_at,cancel) VALUES(1,?,?,0,?,1,0)',
    [booking_time('2026-01-30 15:00:00'), booking_time('2026-01-30 16:00:00'), 'Synthetic earlier correction']);
$blocked = preview($db, '2026-02', '2026-01-30', '2026-02-03', '02:00', automatic: true);
check($blocked['carry_blocked_on'] === '2026-01-30' && $blocked['opening'] === null && $blocked['balance'] === null
    && $blocked['totals'] === $february['totals'], 'An unresolved prior day blocks the carry while keeping independently known month totals');
$db->exec("UPDATE time_adjustments SET status='rejected'");
check(preview($db, '2026-02', '2026-01-30', '2026-02-03', '02:00', automatic: true)['balance'] === 180,
    'Resolving the prior case recomputes the next month without a stored duplicate');
