<?php

require_once __DIR__.'/../lib/attendance.php';
require_once __DIR__.'/../framework/app/Accounts/AccountLifecycleAuthority.php';
require_once __DIR__.'/../framework/app/Vacation/VacationCommand.php';
require_once __DIR__.'/../framework/app/Vacation/TeamCoverage.php';

use App\Accounts\AccountLifecycleAuthority;
use App\Vacation\TeamCoverage;

function check(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
    echo "PASS $message\n";
}
function refused(callable $operation, int $status): bool
{
    try { $operation(); }
    catch (AttendanceError $error) { return $error->status === $status; }
    return false;
}

$db = new Pdo\Sqlite('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys=ON');
$db->exec(<<<'SQL'
CREATE TABLE departments(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT);
CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, password TEXT, auth_source TEXT, role TEXT, account_status TEXT,
    auth_generation INTEGER, supervisor_id INTEGER, department_id INTEGER, regelarbeitszeit INTEGER);
CREATE TABLE work_models(id INTEGER PRIMARY KEY, user_id INTEGER, valid_from TEXT, minutes_json TEXT);
CREATE TABLE Feiertage(datum TEXT);
CREATE TABLE zeiterfassung(user_id INTEGER, startzeit TEXT, endzeit TEXT, pause INTEGER, absence_kind TEXT, beschreibung TEXT);
CREATE TABLE vacation_requests(id INTEGER PRIMARY KEY, user_id INTEGER, start_date TEXT, end_date TEXT, state TEXT);
INSERT INTO departments VALUES (1,'Empfang'),(2,'Labor'),(3,'Extern');
INSERT INTO users VALUES
    (1,'admin','fixture','local','admin','active',1,NULL,NULL,8),
    (2,'owner','fixture','local','user','active',1,5,1,6),
    (3,'colleague-secret','fixture','local','user','active',1,5,1,8),
    (4,'other-team-secret','fixture','local','user','active',1,5,2,8),
    (5,'supervisor','fixture','local','supervisor','active',1,NULL,1,8),
    (6,'inactive','fixture','local','user','inactive',1,5,1,8),
    (7,'outside-team','fixture','local','user','active',1,NULL,3,8),
    (8,'unassigned','fixture','local','user','active',1,NULL,NULL,8);
INSERT INTO work_models VALUES (1,2,'2031-01-01','[360,0,360,360,360,0,0]'),(2,2,'2031-01-09','[360,0,360,0,360,0,0]');
INSERT INTO Feiertage VALUES ('2031-01-08');
INSERT INTO vacation_requests VALUES
    (1,2,'2031-01-06','2031-01-06','pending'),(2,3,'2031-01-06','2031-01-07','pending'),
    (3,3,'2031-01-06','2031-01-06','pending'),(4,6,'2031-01-06','2031-01-06','pending'),
    (5,4,'2031-01-06','2031-01-06','approved');
INSERT INTO zeiterfassung VALUES (3,'2031-01-07T00:00:00+01:00','2031-01-07T08:00:00+01:00',0,'Krankheit','Krankheit');
SQL);
foreach (TeamCoverage::createStatements() as $statement) { $db->exec($statement); }
$db->beginTransaction();
$actor = static fn(int $id) => AccountLifecycleAuthority::capture(att_one($db, 'SELECT * FROM users WHERE id=?', [$id]));
$week = static fn(int $person, ?int $team=null) => TeamCoverage::weekLocked($db, $actor($person), $team, '2031-01-10');
$mine = $week(2);
check(array_column($mine['teams'],'id') === [1] && $mine['settings'] === null, 'Member sees only own team totals');
check(!str_contains(json_encode($mine, JSON_THROW_ON_ERROR), 'secret') && !str_contains(json_encode($mine, JSON_THROW_ON_ERROR), 'Krankheit'), 'Coverage never emits individual names or absence kinds');
check(refused(fn() => $week(2, 2), 403), 'Member cannot select another team');
check($week(8)['selected'] === null && $week(8)['days'] === [], 'Member without a department receives an empty plan');
check(array_column($week(5)['teams'],'id') === [1,2] && refused(fn() => $week(5,3),403), 'Supervisor reaches only own department and current direct-report departments');
check($mine['from'] === '2031-01-06' && $mine['through'] === '2031-01-12', 'Calendar week starts Monday and includes Sunday');
check($mine['days'][0]['scheduled'] === 3 && $mine['days'][0]['remaining'] === 3 && $mine['days'][0]['pending'] === 2, 'Pending people deduplicated and not deducted, inactive people excluded');
check($mine['days'][1]['scheduled'] === 2 && $mine['days'][1]['confirmed_absent'] === 1 && $mine['days'][1]['remaining'] === 1, 'Part-time rest day and confirmed absence reduce planned availability separately');
check($mine['days'][2]['scheduled'] === 0 && $mine['days'][3]['scheduled'] === 2, 'Holiday and newly effective model version affect their relevant days');
$settings = $week(1,1)['settings'];
$input = ['department_id'=>'1','version'=>$settings['version'],'minimum'=>[1=>'3',2=>'2',3=>'4',4=>'',5=>'',6=>'',7=>''], 'reason'=>'Fixture staffing review'];
check(refused(fn() => TeamCoverage::changeLocked($db,$actor(5),$input),403), 'Supervisor cannot change thresholds');
TeamCoverage::changeLocked($db, $actor(1), $input);
$admin = $week(1,1);
check($admin['days'][1]['shortfall'] && $admin['days'][2]['minimum'] === null && !$admin['days'][2]['shortfall'], 'Minimum warning applies to staffed weekday but not holiday');
check(refused(fn() => TeamCoverage::changeLocked($db,$actor(1),$input),409), 'Stale staffing version cannot overwrite updated settings');
check((int) $db->query('SELECT COUNT(*) FROM vacation_team_minimums')->fetchColumn() === 3, 'Only changes append new reasoned minimum rows');
$request = ['id'=>1,'user_id'=>2];
$plan = ['days'=>[['day'=>'2031-01-06','minutes'=>360],['day'=>'2031-01-07','minutes'=>0]]];
$preview = TeamCoverage::approvalPreviewLocked($db,$request,$plan);
check($preview['warning'] && count($preview['days']) === 1 && $preview['days'][0]['remaining'] === 3
    && $preview['days'][0]['remaining_after'] === 2 && $preview['days'][0]['pending'] === 1, 'Preview yields three to two against minimum three and removes current pending request from its other requests count');
$db->exec("INSERT INTO zeiterfassung VALUES (2,'2031-01-06T00:00:00+01:00',NULL,0,'Urlaub','Urlaub')");
$unknown = TeamCoverage::approvalPreviewLocked($db,$request,$plan);
check($unknown['incomplete'] && $unknown['days'][0]['remaining_after'] === null && !$unknown['warning'], 'Malformed absence provides no false availability or shortfall');
$before = $actor(2);
$db->exec('UPDATE users SET auth_generation=2 WHERE id=2');
check(refused(fn() => TeamCoverage::weekLocked($db,$before,null,'2031-01-06'),401), 'Stale account generation is rejected within the snapshot');
try {
    $db->exec('DELETE FROM vacation_team_minimums');
    throw new RuntimeException('Minimum history was deleted');
} catch (PDOException $expected) {
    check((int) $db->query('SELECT COUNT(*) FROM vacation_team_minimums')->fetchColumn() === 3, 'Minimum history is append-only');
}
$db->rollBack();
