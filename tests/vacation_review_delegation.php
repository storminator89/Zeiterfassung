<?php

require __DIR__.'/../lib/attendance.php';
require __DIR__.'/../framework/app/Accounts/AccountLifecycleAuthority.php';
require __DIR__.'/../framework/app/Vacation/VacationCommand.php';
require __DIR__.'/../framework/app/Chrono/ContractAccountSchema.php';
require __DIR__.'/../framework/app/Chrono/ContractBalanceSchema.php';
require __DIR__.'/../framework/app/Vacation/PlanningSchema.php';
require __DIR__.'/../framework/app/Vacation/ReviewDelegation.php';

use App\Accounts\AccountLifecycleAuthority;
use App\Vacation\ReviewDelegation;

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "PASS $message\n";
}

function authority(PDO $db, int $id): AccountLifecycleAuthority
{
    return AccountLifecycleAuthority::capture(att_one($db, 'SELECT * FROM users WHERE id=?', [$id]));
}

function rejects(Closure $operation, int $status): bool
{
    try { $operation(); }
    catch (AttendanceError $error) { return $error->status === $status; }
    return false;
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec(<<<'SQL'
CREATE TABLE app_migrations(version INTEGER PRIMARY KEY);
INSERT INTO app_migrations VALUES(1),(2),(3),(4),(5),(7);
CREATE TABLE departments(id INTEGER PRIMARY KEY, name TEXT);
INSERT INTO departments VALUES(1,'Behandlung'),(2,'Verwaltung');
CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, auth_source TEXT, role TEXT, password TEXT, account_status TEXT, auth_generation INTEGER, department_id INTEGER);
INSERT INTO users VALUES
 (1,'Admin','local','admin','fixture','active',1,2),
 (2,'Vertretung','local','supervisor','fixture','active',1,1),
 (3,'Behandlung','local','user','fixture','active',1,1),
 (4,'Verwaltung','local','user','fixture','active',1,2),
 (5,'Ausgeschieden','local','supervisor','fixture','departed',2,1),
 (6,'Andere Verwaltung','local','admin','fixture','active',1,2);
SQL);
$db->beginTransaction();
check(!ReviewDelegation::canReviewLocked($db, 2, 3), 'V7 refuses delegation before querying planning tables');
$db->exec('INSERT INTO app_migrations VALUES(8)');
foreach (ReviewDelegation::createStatements() as $sql) { $db->exec($sql); }
$admin = authority($db, 1);
$reviewer = authority($db, 2);
$today = ReviewDelegation::today();
$tomorrow = (new DateTimeImmutable($today, new DateTimeZone('Europe/Berlin')))->modify('+1 day')->format('Y-m-d');
$assign = ['action'=>'assign', 'department_id'=>'1', 'reviewer_id'=>'2', 'start_date'=>$today, 'end_date'=>$today, 'reason'=>'Urlaubsvertretung'];
check(rejects(fn() => ReviewDelegation::applyLocked($db, $reviewer, $assign), 403), 'supervisor cannot assign a delegation');
check(rejects(fn() => ReviewDelegation::applyLocked($db, $admin, array_replace($assign, ['reviewer_id'=>'5'])), 409), 'departed reviewer cannot be assigned');
$created = ReviewDelegation::applyLocked($db, $admin, $assign);
check(ReviewDelegation::canReviewLocked($db, 2, 3), 'assignment includes the current Berlin day');
check(!ReviewDelegation::canReviewLocked($db, 2, 2) && !ReviewDelegation::canReviewLocked($db, 2, 4), 'no self-review or review of another team');
check(rejects(fn() => ReviewDelegation::applyLocked($db, $admin, $assign), 409), 'overlapping current assignments fail atomically');
$scheduled = ReviewDelegation::applyLocked($db, $admin, array_replace($assign, ['department_id'=>'2','start_date'=>$tomorrow,'end_date'=>$tomorrow]));
check(!ReviewDelegation::canReviewLocked($db, 2, 4), 'future assignment does not authorize today');
[$predicate, $bindings] = ReviewDelegation::reviewPredicate(2);
$statement = $db->prepare('SELECT u.id FROM users u WHERE '.$predicate.' ORDER BY u.id');
$statement->execute($bindings);
check($statement->fetchAll(PDO::FETCH_COLUMN) === [3], 'queue predicate and single-request authority agree');
$db->exec('UPDATE users SET department_id=2 WHERE id=3');
check(!ReviewDelegation::canReviewLocked($db, 2, 3), 'moving an employee changes review scope immediately');
$db->exec("UPDATE users SET department_id=1,account_status='departed' WHERE id=3");
check(!ReviewDelegation::canReviewLocked($db, 2, 3), 'departed employees are outside delegated scope');
$db->exec("UPDATE users SET account_status='active' WHERE id=3");
$revoke = ['action'=>'revoke', 'delegation_id'=>$created['delegation_id'], 'reason'=>'Vertretung vorzeitig beendet'];
$revoked = ReviewDelegation::applyLocked($db, $admin, $revoke);
check($revoked['revoked'] && !ReviewDelegation::canReviewLocked($db, 2, 3), 'revocation takes effect immediately');
check(ReviewDelegation::applyLocked($db, $admin, $revoke) === $revoked, 'exact revocation replay makes no second event');
check(rejects(fn() => ReviewDelegation::applyLocked($db, $admin, array_replace($revoke, ['reason'=>'Andere Begründung'])), 409), 'different revocation cannot override history');
$replacement = ReviewDelegation::applyLocked($db, $admin, $assign);
check(ReviewDelegation::canReviewLocked($db, 2, 3), 'a revoked schedule can be explicitly replaced');
$db->exec("UPDATE users SET role='user',auth_generation=2 WHERE id=2");
check(!ReviewDelegation::canReviewLocked($db, 2, 3), 'role loss ends delegated authority immediately');
$db->exec("UPDATE users SET role='supervisor',auth_generation=3 WHERE id=2");
check(!ReviewDelegation::canReviewLocked($db, 2, 3), 'restored role does not revive the old generation grant');
ReviewDelegation::applyLocked($db, $admin, $assign);
$db->exec("UPDATE users SET account_status='departed',auth_generation=2 WHERE id=1");
check(!ReviewDelegation::canReviewLocked($db, 2, 3), 'granting administrator departure ends delegated authority');
check(rejects(fn() => ReviewDelegation::applyLocked($db, $admin, $assign), 401), 'stale administrator session cannot mutate grants');
$snapshot = ReviewDelegation::administrationLocked($db, authority($db, 6), 1);
check(count($snapshot['history']) === 4 && $snapshot['history'][3]['revocation_reason'] === $revoke['reason'], 'admin history retains grants, actor and reasons');
check(rejects(fn() => ReviewDelegation::administrationLocked($db, authority($db, 2), 1), 403), 'administration history is admin-only');
foreach (["UPDATE vacation_review_delegations SET reason='rewritten'", 'DELETE FROM vacation_review_revocations'] as $sql) {
    try { $db->exec($sql); }
    catch (PDOException) { echo "PASS delegation history rejects destructive mutation\n"; continue; }
    throw new RuntimeException('An immutable delegation write succeeded.');
}
$db->commit();
