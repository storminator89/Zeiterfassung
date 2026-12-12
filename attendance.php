<?php
require_once __DIR__.'/config.php';
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
$user=(int)$_SESSION['user_id'];
if ($_SERVER['REQUEST_METHOD']==='GET' && ($_GET['format']??'')==='status') {
    attendance_json(function() use($conn,$user) {
        $reference = $_SERVER['HTTP_X_CHRONO_RECEIPT'] ?? null;
        if ($reference !== null && !hash_equals($_SESSION['csrf_token'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
            throw new AttendanceError('Bitte die Anmeldung prüfen.', 403);
        }
        $conn->beginTransaction();
        try {
            $s=$conn->prepare('SELECT id,CAST(id AS TEXT) AS id_string,startzeit,endzeit,pause,absence_kind,planned_minutes FROM zeiterfassung WHERE user_id=? ORDER BY id DESC LIMIT 30');$s->execute([$user]);$records=$s->fetchAll(PDO::FETCH_ASSOC);$s->closeCursor();
            // Existing recent values remain; id_string is exact correction-link metadata only.
            // Public API/extension contracts stay unchanged. Full effective context
            // and state share this read snapshot, including off-page conflicts.
            $s=$conn->prepare('SELECT * FROM zeiterfassung WHERE user_id=?');$s->execute([$user]);$context=$s->fetchAll(PDO::FETCH_ASSOC);$s->closeCursor();
            $conflicts=report_absence_conflicts($context);
            $today=booking_local_date(time());[$weekStart,$weekEnd]=report_week_bounds($today->format('Y-m-d'));
            $finality=['all'=>$conflicts!==[],
                'week'=>report_conflicts_in_period($conflicts,$weekStart,$weekEnd),
                'month'=>report_conflicts_in_period($conflicts,$today->format('Y-m-01'),$today->format('Y-m-t')),
                'year'=>report_conflicts_in_period($conflicts,$today->format('Y-01-01'),$today->format('Y-12-31'))];
            $status=attendance_status($conn,$user);
            $snapshot=['success'=>true,'start_metadata_version'=>1,'records'=>$records,'report_finality'=>$finality,
                'expected_record'=>$status['record_id']===null?null:(string)$status['record_id']]+$status;
            if ($reference !== null) {
                $snapshot['receipt'] = attendance_web_receipt($conn, $user, $reference);
            }
            $conn->commit();return $snapshot;
        } catch(Throwable $e) { if($conn->inTransaction()) { $conn->rollBack(); } throw $e; }
    });
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    attendance_json(fn() => attendance_transition($conn,$user,'web:'.$user,$_POST['event_id']??'',$_POST['action']??'',($_POST['confirm_end_pause']??'')==='1',attendance_expected_record($_POST),true,attendance_start_metadata($_POST)));
}
// Optional explicit own-period comparison; never runs on booking/status paths.
require_once __DIR__.'/lib/own_period_comparison.php';
require_once __DIR__.'/framework/app/View/ExistingUi/OwnPeriodComparison.php';
$comparisonLanguage=valid_language(isset($_GET['lang'])?$_GET['lang']:($_SESSION['lang']??'de'));
$comparisonLoaded=new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin'));
$comparisonThrough=$comparisonLoaded->modify('-1 day')->format('Y-m-d');
$comparisonFrom=$comparisonLoaded->modify('-7 days')->format('Y-m-d');
$ownPeriodComparison=new \App\View\ExistingUi\OwnPeriodComparison($comparisonFrom,$comparisonThrough,$comparisonLanguage);
if ($_SERVER['REQUEST_METHOD']==='GET' && (array_key_exists('compare_from',$_GET) || array_key_exists('compare_through',$_GET))) {
    try { [$comparisonFrom,$comparisonThrough]=own_period_comparison_range($_GET['compare_from']??null,$_GET['compare_through']??null,$comparisonLoaded); }
    catch (InvalidArgumentException) { $comparisonFrom='';$comparisonThrough=''; }
    if ($comparisonFrom==='') { $ownPeriodComparison=new \App\View\ExistingUi\OwnPeriodComparison('','',$comparisonLanguage,requested:true,invalid:true); }
    else {
        try {
            $comparison= native_own_period_comparison($conn,$user,$_SESSION['auth_version']??null,$comparisonFrom,$comparisonThrough);
            $ownPeriodComparison=new \App\View\ExistingUi\OwnPeriodComparison($comparisonFrom,$comparisonThrough,$comparisonLanguage,$comparison,requested:true);
        } catch (AttendanceError $error) {
            if (in_array($error->status,[401,403],true)) { abort_request($error->status,$error->getMessage()); }
            $ownPeriodComparison=new \App\View\ExistingUi\OwnPeriodComparison($comparisonFrom,$comparisonThrough,$comparisonLanguage,requested:true,unavailable:true);
        } catch (Throwable) { $ownPeriodComparison=new \App\View\ExistingUi\OwnPeriodComparison($comparisonFrom,$comparisonThrough,$comparisonLanguage,requested:true,unavailable:true); }
    }
}
// Explicit own-month GET only, before header output; booking/status branches above stay unchanged.
require_once __DIR__.'/lib/own_month_review.php';
require_once __DIR__.'/framework/app/View/ExistingUi/OwnMonthReview.php';
// Match header.php's existing explicit GET choice without changing its session flow.
$monthReviewLanguage=valid_language(isset($_GET['lang'])?$_GET['lang']:($_SESSION['lang']??'de'));
$monthReviewMonth=(new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')))->format('Y-m');
$ownMonthReview=new \App\View\ExistingUi\OwnMonthReview($monthReviewMonth,$monthReviewLanguage,findingsAvailable:true);
if ($_SERVER['REQUEST_METHOD']==='GET' && array_key_exists('month_review',$_GET)) {
    $monthReviewPage=null;
    try {
        $monthReviewMonth=chrono_own_month_review_month($_GET['month_review']);
        if (array_key_exists('month_review_page',$_GET)) { $monthReviewPage=chrono_own_month_review_page($_GET['month_review_page']); }
    } catch (InvalidArgumentException) { $monthReviewMonth=''; }
    if ($monthReviewMonth==='') { $ownMonthReview=new \App\View\ExistingUi\OwnMonthReview('',$monthReviewLanguage,requested:true,invalid:true); }
    else {
        try {
            $monthReviewSnapshot=chrono_native_own_month_review($conn,$user,$_SESSION['auth_version']??null,$monthReviewMonth,$monthReviewPage);
            $ownMonthReview=new \App\View\ExistingUi\OwnMonthReview($monthReviewMonth,$monthReviewLanguage,$monthReviewSnapshot,requested:true,findingsAvailable:true);
        } catch (AttendanceError $error) {
            if (in_array($error->status,[401,403],true)) { abort_request($error->status,$error->getMessage()); }
            $ownMonthReview=new \App\View\ExistingUi\OwnMonthReview($monthReviewMonth,$monthReviewLanguage,requested:true,unavailable:true);
        } catch (Throwable) { $ownMonthReview=new \App\View\ExistingUi\OwnMonthReview($monthReviewMonth,$monthReviewLanguage,requested:true,unavailable:true); }
    }
}
// Optional in-app feedback reads only on the ordinary protected page, never a booking/status transport.
$ownCorrectionDecisions=null;
if ($_SERVER['REQUEST_METHOD']==='GET') {
    require_once __DIR__.'/lib/own_correction_decisions.php';
    require_once __DIR__.'/framework/app/View/ExistingUi/OwnCorrectionDecisions.php';
    try {
        $ownCorrectionDecisions=new \App\View\ExistingUi\OwnCorrectionDecisions($monthReviewLanguage,
            chrono_native_own_correction_decisions($conn,(int)$user,$_SESSION['auth_version']??null));
    } catch (AttendanceError $error) {
        if (in_array($error->status,[401,403],true)) { abort_request($error->status,$error->getMessage()); }
        $ownCorrectionDecisions=new \App\View\ExistingUi\OwnCorrectionDecisions($monthReviewLanguage,unavailable:true);
    } catch (Throwable) { $ownCorrectionDecisions=new \App\View\ExistingUi\OwnCorrectionDecisions($monthReviewLanguage,unavailable:true); }
}
$strictAppUi = true;
require __DIR__ . '/header.php';
$state = $attendanceState;
$ownOpenReview = null;
$ownOpenReviewUnavailable = false;
require_once __DIR__.'/lib/own_open_review.php';
try {
    $ownOpenReview = chrono_native_own_open_review($conn, (int) $_SESSION['user_id'], (string) ($_SESSION['auth_version'] ?? ''));
} catch (Throwable) {
    // A list error never becomes an all-clear, a changed state or an automatic booking.
    $ownOpenReviewUnavailable = true;
}
?>
<main class="container mx-auto px-4 py-8 chrono-page">
    <div class="grid md:grid-cols-3 gap-6 items-start">
        <div class="md:col-span-2 min-w-0">
            <section class="card bg-base-100 shadow-xl">
                <div class="card-body p-4 sm:p-6">
                    <header class="flex items-center gap-3 mb-4">
                        <img src="<?= h($kolibri_icon) ?>" alt="" class="w-10 h-10">
                        <h1 class="text-xl font-bold text-primary mb-0"><?= TITLE ?></h1>
                    </header>
                    <p class="text-lg">Willkommen zurück, <?= h($_SESSION['username']) ?>!</p>
                    <div id="status" data-attendance-status class="text-2xl font-bold mt-2" role="status"><?= h($attendanceLabels[$state]) ?></div>
                    <p id="message" class="text-sm opacity-70" role="status" aria-live="polite">Jede Buchung wird mit Serverzeit bestätigt.</p>
                    <fieldset data-start-metadata class="grid sm:grid-cols-2 gap-3 my-4" disabled>
                        <legend class="text-sm font-semibold">Beim Kommen (optional)</legend>
                        <div><label for="attendance-location" class="block text-sm mb-1">Arbeitsort</label><select id="attendance-location" class="select select-bordered w-full"><option value="office">Büro</option><option value="home_office">Home Office</option><option value="business_trip">Dienstreise</option></select></div>
                        <div><label for="attendance-note" class="block text-sm mb-1">Notiz</label><input id="attendance-note" type="text" maxlength="1000" class="input input-bordered w-full" aria-describedby="attendance-metadata-help"></div>
                        <p id="attendance-metadata-help" class="text-xs opacity-70 sm:col-span-2">Nur für den neuen Start; maximal 1000 UTF-8-Bytes. Keine sensiblen persönlichen Angaben. Bei unbestätigter Buchung bleiben diese Werte unverändert.</p>
                    </fieldset>
                    <div id="actions" data-state="<?= h($state) ?>" class="flex flex-wrap gap-3 mt-3 mb-5" aria-label="Arbeitszeit buchen">
                        <button type="button" data-action="start" class="btn btn-primary" <?= $state !== 'absent' ? 'hidden' : '' ?>><i class="fas fa-sign-in-alt"></i>Kommen</button>
                        <button type="button" data-action="pause_start" class="btn btn-outline" <?= $state !== 'working' ? 'hidden' : '' ?>><i class="fas fa-pause"></i>Pause beginnen</button>
                        <button type="button" data-action="pause_end" class="btn btn-outline" <?= $state !== 'paused' ? 'hidden' : '' ?>><i class="fas fa-play"></i>Pause beenden</button>
                        <button type="button" data-action="end" class="btn btn-secondary" <?= $state === 'absent' ? 'hidden' : '' ?>><i class="fas fa-sign-out-alt"></i>Gehen</button>
                    </div>
                    <details class="text-sm mb-4">
                        <summary class="cursor-pointer font-semibold">Tatsächliche Pausen</summary>
                        <p class="mt-2">Start und Ende jeder Pause werden erfasst. Mindestpausen werden nicht automatisch abgezogen. Bitte die betrieblichen Pausenregeln beachten. Beim Gehen während einer Pause werden Pause und Arbeitstag nach Ihrer Bestätigung gemeinsam beendet.</p>
                    </details>
                    <a class="link link-primary text-sm" href="adjustments.php">Buchung vergessen oder Zeit korrigieren?</a>

                    <form id="absence-form" method="post" action="save.php" class="space-y-5 mt-6 border-t border-base-200 pt-5">
                        <?= csrf_field() ?>
                        <fieldset>
                            <legend class="text-lg font-semibold mb-3">Ereignistyp</legend>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <label class="flex items-center p-3 border border-base-300 rounded-lg hover:bg-base-200 cursor-pointer">
                                    <input type="radio" name="beschreibung" value="Urlaub" class="radio radio-primary mr-3" checked required>
                                    <i class="fas fa-umbrella-beach text-xl mr-2"></i><span><?= EVENT_VACATION ?></span>
                                </label>
                                <label class="flex items-center p-3 border border-base-300 rounded-lg hover:bg-base-200 cursor-pointer">
                                    <input type="radio" name="beschreibung" value="Krankheit" class="radio radio-primary mr-3" required>
                                    <i class="fas fa-stethoscope text-xl mr-2"></i><span><?= EVENT_SICK ?></span>
                                </label>
                            </div>
                        </fieldset>
                        <fieldset>
                            <legend class="text-lg font-semibold mb-3">Datumsbereich</legend>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div><label for="urlaubStart" class="block text-sm font-semibold mb-2">Von</label><input type="date" id="urlaubStart" name="urlaubStart" class="input input-bordered w-full" required></div>
                                <div><label for="urlaubEnde" class="block text-sm font-semibold mb-2">Bis</label><input type="date" id="urlaubEnde" name="urlaubEnde" class="input input-bordered w-full" required></div>
                            </div>
                        </fieldset>
                        <p class="text-sm opacity-70">Urlaub und Krankheit erhalten die Sollminuten Ihres Arbeitszeitmodells. Freie Tage und hinterlegte Feiertage werden ausgelassen. Gutschriften sind keine gestempelten Arbeitszeiten.</p>
                        <p class="text-sm"><a href="dashboard.php?holiday_year=<?= (int)$currentYear ?>#holiday-inventory" target="_blank" rel="noopener noreferrer" class="link link-primary"><?= h(HOLIDAY_INVENTORY_ABSENCE_LINK) ?></a></p>
                        <p id="absence-message" class="text-sm" role="status" aria-live="polite"></p>
                        <button type="submit" class="btn btn-primary"><i class="fas fa-calendar-plus"></i>Abwesenheit erfassen</button>
                    </form>
                </div>
            </section>
        </div>
        <aside class="min-w-0">
            <?php require __DIR__.'/lib/own_open_review_view.php'; ?>
            <?php require __DIR__.'/lib/native_own_month_review_view.php'; ?>
            <section class="card bg-base-100 shadow-xl hover:shadow-2xl transition-shadow duration-300">
                <div class="card-body p-4 sm:p-6">
                    <h2 class="card-title text-2xl mb-4"><i class="fas fa-chart-bar mr-2"></i><?= STATISTICS_WORKING_TIMES ?></h2>
                    <div class="stats stats-vertical shadow w-full">
                        <div class="stat"><div class="stat-figure text-primary"><i class="fas fa-calendar-day fa-2x"></i></div><div class="stat-title"><?= TABLE_HEADER_WORKING_DAYS ?></div><div class="stat-value"><?= (int)$workingDaysThisMonth ?></div><div class="stat-desc"><?= h($currentMonthName) ?></div></div>
                        <div class="stat"><div class="stat-figure text-primary"><i class="fas fa-clock fa-2x"></i></div><div class="stat-title"><?= TABLE_HEADER_TOTAL_OVERTIME ?></div><div data-report-period="all" data-report-presentation="<?= $reportTotalUnresolved ? 'unresolved' : 'current' ?>" class="stat-value <?= $reportTotalUnresolved ? '' : ($totalOverHours > 0 ? 'text-success' : 'text-error') ?>"><?= h($totalOverHoursFormatted) ?></div><p class="text-sm opacity-70 mt-2" style="white-space: normal;"><?= h(DASHBOARD_OVERTIME_INFO) ?></p></div>
                        <div class="stat"><div class="stat-figure text-primary"><i class="fas fa-business-time fa-2x"></i></div><div class="stat-title"><?= TABLE_HEADER_REGULAR_WORKING_HOURS ?></div><div class="stat-value"><?= h(home_daily_hours($conn, (int)$user, date('Y-m-d'))) ?></div><div class="stat-desc"><?= LABEL_HOURS_PER_DAY ?></div></div>
                    </div>
                    <?php if (!empty($feiertageDieseWoche)): ?><div class="alert alert-info mt-4"><div><h3 class="font-bold"><?= HOLIDAYS_THIS_WEEK ?></h3><?php foreach($feiertageDieseWoche as $holiday): ?><p class="text-sm"><?= h(date('d.m.Y', strtotime($holiday['datum']))) ?> · <?= h($holiday['name']) ?></p><?php endforeach; ?></div></div><?php endif; ?>
                    <a href="dashboard.php" class="link link-primary mt-4">Zur Auswertung</a>
                </div>
            </section>
        </aside>
    </div>
    <?php require __DIR__.'/lib/native_own_period_comparison_view.php'; ?>
    <?php require __DIR__.'/lib/native_own_correction_decisions_view.php'; ?>
    <section id="timeRecordsContainer" class="mt-8" aria-label="Erfasste Arbeitszeiten"><p role="status">Arbeitszeiten werden geladen …</p></section>
</main>
</div>
</body>
</html>
