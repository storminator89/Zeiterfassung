<?php

use App\Accounts\AccountLifecycleAuthority;
use App\Vacation\LeaveAccount;
use App\Vacation\LeaveAccountActivation;
use App\Vacation\PlanningSchema;
use App\Vacation\VacationCalendar;
use App\Vacation\VacationCommand;
use App\Vacation\VacationWorkflow;

// A fresh anonymous schema and synthetic timestamps. No application file is opened.
if (PHP_SAPI !== 'cli' || $argc !== 1) { exit(2); }
$root = dirname(__DIR__);
require $root.'/framework/vendor/autoload.php';
require $root.'/lib/attendance.php';
require $root.'/lib/practice.php';
$db = new Pdo\Sqlite('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$mapping = json_decode(file_get_contents($root.'/docs/framework/schema-map.json'),true,512,JSON_THROW_ON_ERROR);
(require $root.'/framework/database/fixtures/vacation_workflow_v7.php')($db,$mapping);
foreach (PlanningSchema::createStatements() as $sql) { $db->exec($sql); }
$db->exec('INSERT INTO app_migrations(version) VALUES(8)');
practice_connection($db);
$db->exec("INSERT INTO departments(id,name) VALUES(1,'Synthetic team')");
foreach ([['employee','user',6,1],['manager','admin',8,1],['delegate','supervisor',8,1],['other','user',8,null]] as [$name,$role,$hours,$team]) {
    att_exec($db,'INSERT INTO users(username,email,password,role,regelarbeitszeit,department_id,account_status,auth_generation) VALUES(?,?,?,?,?,?,?,?)',
        [$name,$name.'@example.invalid','synthetic-password-fingerprint',$role,$hours,$team,'active',1]);
}
$actor = static fn (int $id): AccountLifecycleAuthority => AccountLifecycleAuthority::capture(att_one($db,'SELECT * FROM users WHERE id=?',[$id]));
$employee = $actor(1);
$admin = $actor(2);

function check(bool $ok, string $test): void
{
    if (!$ok) { throw new RuntimeException($test); }
    echo "PASS $test\n";
}

function conflict(callable $work): bool
{
    try { $work(); } catch (AttendanceError $error) { return $error->status===409; }
    return false;
}

$work = static function (callable $action) use ($db): mixed {
    $db->beginTransaction();
    try { $result = $action(); $db->commit(); return $result; }
    catch (Throwable $error) { $db->rollBack(); throw $error; }
};
$command = static function (AccountLifecycleAuthority $authority, array $data) use ($work,$db): array {
    return $work(static function () use ($db,$authority,$data): array {
        return VacationWorkflow::applyLocked($db,$authority,VacationCommand::fromArray($data+[
            'command_id'=>bin2hex(random_bytes(16)), 'reason'=>'Synthetic confirmed decision',
        ]),static function (string $reason, Closure $operation) use ($authority): mixed {
            $GLOBALS['audit_actor'] = 'web:'.$authority->id;
            $GLOBALS['audit_reason'] = $reason;
            return $operation();
        },true);
    });
};
$adjust = static fn (int $year, string $kind, int $days, ?string $commandId=null) => $work(static fn () => LeaveAccount::recordAllowance($db,$admin->id,[
    'user_id'=>'1','year'=>(string)$year,'kind'=>$kind,'days'=>(string)$days,'reason'=>'Synthetic approved allowance','command_id'=>$commandId??bin2hex(random_bytes(16)),
]));
$submit = static fn (string $start,string $end) => $command($employee,['action'=>'request','start_date'=>$start,'end_date'=>$end]);
$review = static fn (array $request) => $work(static fn () => VacationWorkflow::approvalPreviewLocked($db,$admin,(int)$request['request_id'],true));
$act = static fn (AccountLifecycleAuthority $authority,string $action,array $request,array $extra=[]) => $command($authority,[
    'action'=>$action,'request_id'=>$request['request_id'],'revision'=>$request['revision'],
]+$extra);
$effective = LeaveAccount::today();
$start = (new DateTimeImmutable($effective))->modify('next monday');
$days = array_map(fn (int $offset): string => $start->modify('+'.$offset.' days')->format('Y-m-d'),range(0,4));
$year = (int)$start->format('Y');

// A reserved future request and an existing unlinked booking are previewed at cutover.
$existing = $submit($days[0],$days[0]);
$work(fn () => practice_absence_apply_locked($db,1,$days[1],$days[1],'Urlaub'));
$preview = $work(fn () => LeaveAccountActivation::preview($db,$effective));
check($preview['issues'] !== [] && count($preview['items'])===2,'Opening preview lists existing reservation and confirmed legacy credit');
$openingId = bin2hex(random_bytes(16));
$adjust($year,'opening',4,$openingId);
$adjust($year,'opening',4,$openingId);
check($db->query('SELECT COUNT(*) FROM vacation_allowances')->fetchColumn()===1,'Exact allowance replay has one ledger entry');
check(conflict(fn () => $adjust($year,'carry',2)),'Opening balance and separate carry cannot be counted twice');
check(conflict(fn () => $work(fn () => LeaveAccountActivation::activate($db,2,$effective,$preview['hash']))), 'Stale opening snapshot is rejected');
$preview = $work(fn () => LeaveAccountActivation::preview($db,$effective));
$work(fn () => LeaveAccountActivation::activate($db,2,$effective,$preview['hash']));
$work(fn () => LeaveAccountActivation::activate($db,2,$effective,$preview['hash']));
check(LeaveAccount::balance($db,1,$year)===['year'=>$year,'allowance'=>4,'reserved'=>1,'approved'=>1,'taken'=>0,'available'=>2],
    'Activation retains commitments once without touching existing credits');
check(conflict(fn () => $submit($days[0],$days[0])),'One day cannot be reserved twice');
check(conflict(fn () => $submit($days[2],$days[4])),'Insufficient balance rolls back a multi-day request');
check($db->query('SELECT COUNT(*) FROM vacation_requests')->fetchColumn()===1,'Refused requests have no receipt and no added row');

$calendar = static fn (AccountLifecycleAuthority $owner, array $request, string $title = 'Urlaub'): array =>
    $work(static fn () => VacationCalendar::ownApprovedLocked($db, $owner, (int) $request['request_id'], $title));
check($calendar($employee, $existing) === [], 'Pending leave cannot be exported');

$plan = $review($existing);
$approved = $act($admin,'approve',$existing,['plan_hash'=>$plan['plan_hash']]);
$event = $calendar($employee, $approved);
check($calendar($admin, $approved) === [] && $calendar($employee, $approved) === $event,
    'Only the owner can download an approved request and repeated downloads are stable');
$lines = explode("\r\n", $event['content']);
check(count($lines) === 13 && $lines[0] === 'BEGIN:VCALENDAR' && $lines[11] === 'END:VCALENDAR' && $lines[12] === ''
    && preg_match('/\AUID:[a-f0-9]{64}\z/', $lines[4]) && preg_match('/\ADTSTAMP:[0-9]{8}T[0-9]{6}Z\z/', $lines[5])
    && $lines[6] === 'DTSTART;VALUE=DATE:'.$start->format('Ymd')
    && $lines[7] === 'DTEND;VALUE=DATE:'.$start->modify('+1 day')->format('Ymd')
    && $lines[8] === 'SUMMARY:Urlaub' && $lines[9] === 'CLASS:PRIVATE'
    && !str_contains($event['content'], 'employee') && !str_contains($event['content'], 'Synthetic'),
    'Private one-day ICS contains only dates, opaque UID and localized title');
$creditId = (int)$approved['credited_record_ids'][0];
check(att_one($db,'SELECT planned_minutes FROM zeiterfassung WHERE id=?',[$creditId])['planned_minutes']===360,
    'One full leave day credits the employee’s six scheduled hours');
check(conflict(fn () => LeaveAccount::guardCorrection($db,att_one($db,'SELECT * FROM zeiterfassung WHERE id=?',[$creditId]),true,null)), 'Generic cancellation cannot bypass the adopted vacation ledger');
check(LeaveAccount::balance($db,1,$year)['available']===2 && LeaveAccount::balance($db,1,$year)['reserved']===0,
    'Approval replaces the reservation without a second debit');
$cancel = $act($employee,'request_cancel',$approved);
check(LeaveAccount::balance($db,1,$year)['available']===2,'A cancellation request does not yet release approved days');
check($calendar($employee, $approved) === [], 'Cancellation pending disables a previous calendar link');
$cancelled = $act($admin,'approve_cancel',$cancel);
check($calendar($employee, $approved) === [], 'A cancelled request cannot be downloaded');
check($cancelled['state']==='cancelled' && LeaveAccount::balance($db,1,$year)['available']===3,
    'Approved cancellation releases exactly its original day');
check(att_one($db,'SELECT id FROM zeiterfassung WHERE id=?',[$creditId])===null && $db->query('SELECT COUNT(*) FROM vacation_credits')->fetchColumn()===1,
    'Cancellation removes the checked credit and retains its approval history');
$new = $submit($days[2],$days[3]);
check(conflict(fn () => $adjust($year,'adjustment',-2)),'A negative adjustment cannot remove committed entitlement');
$act($employee,'withdraw',$new);
check(LeaveAccount::balance($db,1,$year)['available']===3,'Withdrawal releases only the reservation');

$holiday = $days[4];
att_exec($db,'INSERT INTO Feiertage(datum,name) VALUES(?,?)',[$holiday,'Synthetic holiday']);
check(conflict(fn () => $submit($holiday,$holiday)),'A holiday has no vacation entitlement debit');
$yearLeft = $year+1;
$yearRight = $year+2;
$from = "$yearLeft-12-29";
$to = "$yearRight-01-05";
$adjust($yearLeft,'entitlement',8);
check(conflict(fn () => $submit($from,$to)),'A cross-year request requires available leave in both years');
$adjust($yearRight,'entitlement',8);
$cross = $submit($from,$to);
check($cross['state']==='pending' && LeaveAccount::balance($db,1,$yearLeft)['reserved']>0
    && LeaveAccount::balance($db,1,$yearRight)['reserved']>0, 'Cross-year reservation posts to each calendar year');

$approvedCross = $act($admin, 'approve', $cross, ['plan_hash' => $review($cross)['plan_hash']]);
$crossEvent = $calendar($employee, $approvedCross, '休假')['content'];
check(str_contains($crossEvent, 'DTSTART;VALUE=DATE:'.$yearLeft.'1229')
    && str_contains($crossEvent, 'DTEND;VALUE=DATE:'.$yearRight.'0106')
    && str_contains($crossEvent, 'SUMMARY:休假') && !str_contains($crossEvent, $lines[4]),
    'A cross-year event includes the last vacation day, uses a distinct UID and supports Unicode');
