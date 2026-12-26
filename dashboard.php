<?php
include 'header.php';
require_once __DIR__ . '/lib/calendar_range.php';
require_once __DIR__ . '/lib/holiday_inventory.php';
require_once __DIR__ . '/lib/dashboard_presentation.php';

// Fetch user's regular working hours and previous overtime
$stmt = $conn->prepare('SELECT regelarbeitszeit, ueberstunden FROM users WHERE id = :user_id');
$stmt->bindParam(':user_id', $user_id, PDO::PARAM_INT);
$stmt->execute();
$userData = $stmt->fetch(PDO::FETCH_ASSOC);
$userRegularWorkingHours = $userData['regelarbeitszeit'] ?? 8;
$previousOvertime = $userData['ueberstunden'] ?? 0.0;

// Current date details
$currentWeekNumber = date("W");
$currentYear = date("Y");
$currentMonth = date("m");
$currentMonthName = $months[$currentMonth];

// Fetch working hours data
$totalHoursThisWeek = $totalHoursThisWeek ?? 0;
$totalHoursThisMonth = $totalHoursThisMonthFromRecords ?? 0;
$workingHoursThisMonth = $workingHoursThisMonth ?? 0;
$totalOverHours = $totalOverHours ?? 0;
$overHoursThisWeek = $totalHoursThisWeek - $expectedHoursThisWeek;
$overHoursThisMonth = $overHoursThisMonth ?? 0;
$overHoursThisYear = $overHoursThisYear ?? 0;

// Use the visible week, not a fixed cutoff relative to today. The reporting
// records from header.php are already restricted to this signed-in user.
$calendarRange = calendar_visible_week($_GET['calendar_date'] ?? null, new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')));
$stmt = $conn->prepare('SELECT datum, name FROM Feiertage WHERE datum >= ? AND datum < ? ORDER BY datum');
$stmt->execute([$calendarRange['start']->format('Y-m-d'), $calendarRange['end']->format('Y-m-d')]);
$eventLabels = ['Arbeit' => WORK, 'Urlaub' => EVENT_VACATION, 'Krankheit' => EVENT_SICK, 'Feiertag' => EVENT_HOLIDAY];
// BEGIN checked native calendar input
// Header keeps the original rows, visible diagnostics and own correction links.
// Match calendarWeek(): an invalid row has no trustworthy calendar projection.
$dashboardRows = ChronoDashboardRows::fromRecords(
    $records, $firstDayOfWeek, $lastDayOfWeek, $currentMonthStart, $currentMonthEnd,
);
$events = calendar_range_events($dashboardRows->records, $stmt->fetchAll(PDO::FETCH_ASSOC), $calendarRange, $eventLabels);
$calendarLink = static fn(string $day): string => 'dashboard.php?calendar_date=' . rawurlencode($day) . '#calendar';
$holidayYear = holiday_inventory_year($_GET['holiday_year'] ?? null, (int)$currentYear);
$holidayInventory = holiday_inventory($conn, $holidayYear['year']);

// Explicit own stored-credit year review; no extra query or write in Native.
require_once __DIR__.'/lib/own_absence_year.php';
require_once __DIR__.'/lib/own_absence_year_copy.php';
require_once __DIR__.'/lib/native_own_absence_year_view.php';
$absenceYearCopy=chrono_own_absence_year_copy((string)($_SESSION['lang']??'de'));
$absenceYearState='idle';$absenceYearData=null;
if (array_key_exists('absence_year',$_GET) || array_key_exists('absence_page',$_GET)) {
    try {
        $absenceYearData=chrono_own_absence_year_projection($records,$_GET['absence_year']??null,$_GET['absence_page']??null,
            new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')));
        $absenceYearState='loaded';
    } catch (InvalidArgumentException) { $absenceYearState='invalid'; }
    catch (Throwable) { $absenceYearState='unavailable'; }
}
$absenceYearContext=['calendar_date'=>$calendarRange['start']->format('Y-m-d'),'holiday_year'=>(string)$holidayInventory['year']];

// Completed booking days only, using local dates rather than SQLite UTC DATE().
$monthDays=array_filter($reportDays,fn($day)=>$day>=$currentMonthStart&&$day<=$currentMonthEnd,ARRAY_FILTER_USE_KEY);
$workedDays=count($monthDays);
$averageDailyHours=$workedDays>0?$totalHoursThisMonth/$workedDays:0;
$productivityScore=report_percentage($totalHoursThisMonth,$workingHoursThisMonth);
$weeklyExpectedHours=$expectedHoursThisWeek;
$weeklyProductivityScore=report_percentage($totalHoursThisWeek,$weeklyExpectedHours);
$userRegularWorkingHours=planned_minutes($conn,(int)$user_id,date('Y-m-d'))/60;

// BEGIN native dashboard presentation: already-authorized rows, no SQL or accounting.
$nativeDashboardComponents = $dashboardRows->components;
$nativeDashboardPresentation = [];
foreach (['all' => $reportTotalUnresolved, 'week' => $reportWeekUnresolved,
    'month' => $reportMonthUnresolved, 'year' => $reportYearUnresolved] as $period => $unresolved) {
    // Native's existing header declares all report sums incomplete for any bad row.
    // Keep that conservative boundary; do not invent a date for unreadable starts.
    $nativeDashboardPresentation[$period] = $unresolved ? 'unresolved' : (!empty($reportInvalidRecords) ? 'incomplete' : 'current');
}
$nativeDashboardState = static fn(string $period): string => $nativeDashboardPresentation[$period];
$nativeDashboardValue = static fn(string|int $value, string $period): string|int => match ($nativeDashboardPresentation[$period]) {
    'unresolved' => DASHBOARD_REPORT_UNRESOLVED,
    'incomplete' => DASHBOARD_REPORT_INCOMPLETE,
    default => $value,
};
// END native dashboard presentation.

// Theme Mode aus der Session lesen
$theme_mode = $_SESSION['theme_mode'] ?? 'light';

// Darkmode-Klassen für Body setzen
if ($theme_mode === 'dark') {
    $bodyClass = 'bg-gray-900 text-gray-100';
} else {
    $bodyClass = 'bg-base-200';
}

// Function to format hours as HH:MM
function formatHoursAsHHMM($hours)
{
    return report_format_hours((float)$hours);
}

// Function to calculate remaining hours to work
function calculateRemainingHours($workedHours, $expectedHours)
{
    $remaining = $expectedHours - $workedHours;
    return $remaining > 0 ? formatHoursAsHHMM($remaining) : '00:00';
}
?>

<!DOCTYPE html>
<html lang="<?= $lang ?>" data-theme="<?= $theme_mode ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= TITLE ?> - Dashboard</title>
    <link rel="icon" href="assets/brand/favicon-32.png?v=chrono-q1" type="image/png">

    <!-- DaisyUI and Tailwind CSS -->
    <link href="https://cdn.jsdelivr.net/npm/daisyui@3.9.4/dist/full.css" integrity="sha384-4Qs/mIQb5GwPcwji6XaJ13KKUQBHdxy1lUIOyYdw5ZtIpFffnfv+pDddDJXAISSq" crossorigin="anonymous" rel="stylesheet" type="text/css" />
    <script src="https://cdn.tailwindcss.com"></script>

    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">

    <!-- Toast UI Calendar -->
    <link rel="stylesheet" href="https://uicdn.toast.com/calendar/v2.1.3/toastui-calendar.min.css" />
    <script src="https://uicdn.toast.com/calendar/v2.1.3/toastui-calendar.js"></script>

    <!-- Custom CSS -->
    <link rel="stylesheet" type="text/css" href="./assets/css/main.css">

    <style>
        .stat-value {
            font-size: 2rem;
        }

        .calendar-container {
            height: 700px;
            overflow: hidden;
            border-radius: 1rem;
        }

        .toastui-calendar-milestone,
        .toastui-calendar-task {
            display: none !important;
        }

        .stat,
        .stat-title,
        .stat-value,
        .stat-desc {
            color: white !important;
        }

        .info-tooltip {
            position: relative;
            display: inline-block;
            cursor: help;
        }

        .info-tooltip .tooltiptext {
            visibility: hidden;
            width: 350px;
            background-color: #2a4365;
            color: #e2e8f0;
            text-align: left;
            border-radius: 6px;
            padding: 10px;
            position: absolute;
            z-index: 1;
            bottom: 125%;
            left: 50%;
            margin-left: -125px;
            opacity: 0;
            transition: opacity 0.3s;
            font-size: 0.9rem;
            line-height: 1.4;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15);
            word-wrap: break-word;
        }

        .info-tooltip .tooltiptext::after {
            content: "";
            position: absolute;
            top: 100%;
            left: 50%;
            margin-left: -5px;
            border-width: 5px;
            border-style: solid;
            border-color: #555 transparent transparent transparent;
        }

        .info-tooltip:hover .tooltiptext {
            visibility: visible;
            opacity: 1;
        }
    </style>
</head>

<body class="<?= $bodyClass ?>">
    <div class="container mx-auto px-4 py-8">
        <h2 class="text-4xl font-bold mb-8 text-center"><?= DASHBOARD_TITLE ?></h2>

        <p class="text-sm opacity-70 mb-6"><?= h(sprintf(DASHBOARD_CURRENT_PERIOD_NOTE, $firstDayOfWeek, $lastDayOfWeek, $currentMonthStart, $currentMonthEnd)) ?></p>

        <?php chrono_native_own_absence_year_view($absenceYearData,$absenceYearState,$absenceYearCopy,$absenceYearContext,(string)$currentYear); ?>

        <details id="holiday-inventory" class="mb-6 text-sm border border-base-300 rounded-box p-3" <?= array_key_exists('holiday_year', $_GET) ? 'open' : '' ?>>
            <summary class="cursor-pointer font-semibold"><?= h(HOLIDAY_INVENTORY_TITLE) ?> · <?= (int)$holidayInventory['year'] ?> · <?= h(HOLIDAY_INVENTORY_UNVERIFIED) ?></summary>
            <p class="mt-3"><?= h(HOLIDAY_INVENTORY_ACTION) ?></p>
            <p class="mt-2 opacity-70"><?= h(HOLIDAY_INVENTORY_LIMIT) ?></p>
            <form method="get" action="dashboard.php#holiday-inventory" class="flex flex-wrap items-end gap-2 mt-3">
                <input type="hidden" name="calendar_date" value="<?= h($calendarRange['start']->format('Y-m-d')) ?>">
                <div><label for="holiday-year" class="block"><?= h(HOLIDAY_INVENTORY_YEAR) ?></label><input id="holiday-year" name="holiday_year" type="number" min="1" max="9999" step="1" required value="<?= (int)$holidayInventory['year'] ?>" class="input input-bordered input-sm w-28"></div>
                <button type="submit" class="btn btn-outline btn-sm"><?= h(HOLIDAY_INVENTORY_SHOW) ?></button>
            </form>
            <details class="mt-3">
                <summary class="cursor-pointer"><?= h(HOLIDAY_INVENTORY_YEARS_TITLE) ?></summary>
                <p class="mt-2 opacity-70"><?= h(HOLIDAY_INVENTORY_YEARS_NOTE) ?></p>
                <?php if ($holidayInventory['stored_years_truncated']): ?><p class="mt-2"><?= h(HOLIDAY_INVENTORY_YEARS_LIMITED) ?></p><?php endif; ?>
                <?php if ($holidayInventory['stored_years'] === []): ?><p class="mt-2"><?= h(HOLIDAY_INVENTORY_YEARS_EMPTY) ?></p><?php else: ?>
                <ul class="list-disc pl-5 mt-2 max-h-32 overflow-y-auto">
                    <?php foreach ($holidayInventory['stored_years'] as $storedYear): ?><li><a class="link" href="<?= h('dashboard.php?'.http_build_query(['calendar_date'=>$calendarRange['start']->format('Y-m-d'),'holiday_year'=>$storedYear['year']]).'#holiday-inventory') ?>"><?= h(sprintf(HOLIDAY_INVENTORY_YEAR_ROWS,$storedYear['year'],$storedYear['count'])) ?></a></li><?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </details>
            <?php if ($holidayInventory['unassigned_year_rows'] > 0): ?><p class="mt-2" role="status"><?= h(sprintf(HOLIDAY_INVENTORY_UNASSIGNED_ROWS, $holidayInventory['unassigned_year_rows'])) ?></p><?php endif; ?>
            <?php if ($holidayYear['invalid']): ?><p class="mt-2" role="status"><?= h(HOLIDAY_INVENTORY_INVALID_YEAR) ?></p><?php endif; ?>
            <p class="mt-3 font-semibold"><?= h(sprintf(HOLIDAY_INVENTORY_COUNT, count($holidayInventory['rows']))) ?></p>
            <?php if ($holidayInventory['truncated'] || $holidayInventory['invalid_dates']): ?><p class="mt-2"><?= h(HOLIDAY_INVENTORY_DATA_ISSUE) ?></p><?php endif; ?>
            <?php if ($holidayInventory['rows'] === []): ?><p class="mt-2"><?= h(HOLIDAY_INVENTORY_EMPTY) ?></p><?php else: ?>
            <ul class="list-disc pl-5 mt-2 max-h-64 overflow-y-auto" aria-label="<?= h(HOLIDAY_INVENTORY_TITLE) ?>">
                <?php foreach ($holidayInventory['rows'] as $holiday): ?><li><?= h($holiday['datum']) ?> · <?= h($holiday['name']) ?></li><?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </details>

        <!-- Overall Stats -->
        <div class="mb-8">
            <h3 class="text-2xl font-semibold mb-4"><?= DASHBOARD_OVERALL_STATS ?></h3>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                <div class="stat bg-gradient-to-br from-indigo-600 to-indigo-700 rounded-box shadow-lg">
                    <div class="stat-figure opacity-70">
                        <i class="fas fa-user-clock fa-3x"></i>
                    </div>
                    <div class="stat-title text-lg font-semibold opacity-80" style="white-space: normal;"><?= DASHBOARD_REGULAR_HOURS ?></div>
                    <div class="stat-value"><?= formatHoursAsHHMM($userRegularWorkingHours) ?></div>
                    <div class="stat-desc text-sm font-medium opacity-80"><?= DASHBOARD_HOURS_PER_DAY ?></div>
                </div>
                <div class="stat bg-gradient-to-br from-indigo-500 to-indigo-600 rounded-box shadow-lg">
                    <div class="stat-figure opacity-70">
                        <i class="fas fa-trophy fa-3x"></i>
                    </div>
                    <div class="stat-title text-lg font-semibold opacity-80" style="white-space: normal;"><?= DASHBOARD_WEEKS_WORKED ?></div>
                    <div data-report-period="all" data-report-presentation="<?= $nativeDashboardState('all') ?>" class="stat-value"><?= $nativeDashboardValue($weeksCount, 'all') ?></div>
                    <div data-report-period="all" data-report-presentation="<?= $nativeDashboardState('all') ?>" class="stat-desc text-sm font-medium opacity-80">
                        <?= $nativeDashboardState('all') !== 'current' ? DASHBOARD_REPORT_REVIEW_HINT : ($isFirstWeek ? DASHBOARD_FIRST_WEEK : DASHBOARD_KEEP_GOING) ?>
                    </div>
                </div>
                <div class="stat bg-gradient-to-br from-indigo-400 to-indigo-500 rounded-box shadow-lg">
                    <div class="stat-figure opacity-70">
                        <i class="fas fa-hourglass-half fa-3x"></i>
                    </div>
                    <div class="stat-title text-lg font-semibold opacity-80" style="white-space: normal;">
                        <?= DASHBOARD_TOTAL_OVERTIME ?>
                        <span class="info-tooltip">
                            <i class="fas fa-info-circle"></i>
                            <span class="tooltiptext"><?= nl2br(DASHBOARD_OVERTIME_INFO) ?></span>
                        </span>
                    </div>
                    <div data-report-period="all" data-report-presentation="<?= $nativeDashboardState('all') ?>" class="stat-value"><?= $nativeDashboardValue(formatHoursAsHHMM($totalOverHours), 'all') ?></div>
                    <p data-report-period="all" data-report-presentation="<?= $nativeDashboardState('all') ?>" class="text-sm opacity-70 mt-2" style="white-space: normal;"><?= h(sprintf(DASHBOARD_RECORDED_AS_OF, $recordedDayBalances['as_of_day'], $nativeDashboardValue(formatHoursAsHHMM($recordedDayBalances['as_of_hours']), 'all'))) ?></p>
                    <p class="text-sm opacity-70 mt-2" style="white-space: normal;"><?= h(DASHBOARD_OVERTIME_INFO) ?></p>
                    <div data-report-period="year" data-report-presentation="<?= $nativeDashboardState('year') ?>" class="stat-desc text-sm font-medium opacity-80">
                        <?= sprintf(DASHBOARD_OVER_HOURS_YEAR, $nativeDashboardValue(formatHoursAsHHMM($overHoursThisYear), 'year')) ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Weekly Overview -->
        <div class="mb-8">
            <h3 class="text-2xl font-semibold mb-4"><?= DASHBOARD_WEEKLY_OVERVIEW ?></h3>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                <div class="stat bg-gradient-to-br from-blue-600 to-blue-700 rounded-box shadow-lg">
                    <div class="stat-figure opacity-70">
                        <i class="fas fa-clock fa-3x"></i>
                    </div>
                    <div class="stat-title text-lg font-semibold opacity-80" style="white-space: normal;"><?= DASHBOARD_WEEKLY_HOURS ?></div>
                    <div data-report-period="week" data-report-presentation="<?= $nativeDashboardState('week') ?>" class="stat-value"><?= $nativeDashboardValue(formatHoursAsHHMM($totalHoursThisWeek), 'week') ?></div>
                    <div data-report-period="week" data-report-presentation="<?= $nativeDashboardState('week') ?>" class="stat-desc text-sm font-medium opacity-80" style="white-space: normal;">
                        <span class="block" data-report-component="work"><?= h(sprintf(DASHBOARD_COMPLETED_WORK, $nativeDashboardValue(formatHoursAsHHMM($nativeDashboardComponents['week_work_minutes'] / 60), 'week'))) ?></span>
                        <span class="block" data-report-component="absence"><?= h(sprintf(DASHBOARD_ABSENCE_CREDIT, $nativeDashboardValue(formatHoursAsHHMM($nativeDashboardComponents['week_absence_minutes'] / 60), 'week'))) ?></span>
                    </div>
                </div>
                <div class="stat bg-gradient-to-br from-blue-500 to-blue-600 rounded-box shadow-lg">
                    <div class="stat-figure opacity-70">
                        <i class="fas fa-hourglass-half fa-3x"></i>
                    </div>
                    <div class="stat-title text-lg font-semibold opacity-80" style="white-space: normal;"><?= DASHBOARD_REMAINING_HOURS_WEEK ?></div>
                    <div data-report-period="week" data-report-presentation="<?= $nativeDashboardState('week') ?>" class="stat-value"><?= $nativeDashboardValue(calculateRemainingHours($totalHoursThisWeek, $expectedHoursThisWeek), 'week') ?></div>
                </div>
                <div class="stat bg-gradient-to-br from-blue-400 to-blue-500 rounded-box shadow-lg">
                    <div class="stat-figure opacity-70">
                        <i class="fas fa-tachometer-alt fa-3x"></i>
                    </div>
                    <div class="stat-title text-lg font-semibold opacity-80" style="white-space: normal;">
                        <?= DASHBOARD_WEEKLY_PRODUCTIVITY ?>
                        <span class="info-tooltip">
                            <i class="fas fa-info-circle"></i>
                            <span class="tooltiptext"><?= nl2br(DASHBOARD_WEEKLY_PRODUCTIVITY_INFO) ?></span>
                        </span>
                    </div>
                    <div data-report-period="week" data-report-presentation="<?= $nativeDashboardState('week') ?>" class="stat-value"><?= $nativeDashboardValue(number_format($weeklyProductivityScore, 1) . '%', 'week') ?></div>
                </div>
            </div>
        </div>

        <!-- Monthly Overview -->
        <div class="mb-8">
            <h3 class="text-2xl font-semibold mb-4"><?= DASHBOARD_MONTHLY_OVERVIEW ?></h3>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                <div class="stat bg-gradient-to-br from-teal-600 to-teal-700 rounded-box shadow-lg">
                    <div class="stat-figure opacity-70">
                        <i class="fas fa-calendar fa-3x"></i>
                    </div>
                    <div class="stat-title text-lg font-semibold opacity-80" style="white-space: normal;"><?= DASHBOARD_MONTHLY_HOURS ?></div>
                    <div data-report-period="month" data-report-presentation="<?= $nativeDashboardState('month') ?>" class="stat-value"><?= $nativeDashboardValue(formatHoursAsHHMM($totalHoursThisMonth), 'month') ?></div>
                    <div data-report-period="month" data-report-presentation="<?= $nativeDashboardState('month') ?>" class="stat-desc text-sm font-medium opacity-80" style="white-space: normal;">
                        <span class="block" data-report-component="work"><?= h(sprintf(DASHBOARD_COMPLETED_WORK, $nativeDashboardValue(formatHoursAsHHMM($nativeDashboardComponents['month_work_minutes'] / 60), 'month'))) ?></span>
                        <span class="block" data-report-component="absence"><?= h(sprintf(DASHBOARD_ABSENCE_CREDIT, $nativeDashboardValue(formatHoursAsHHMM($nativeDashboardComponents['month_absence_minutes'] / 60), 'month'))) ?></span>
                    </div>
                    <div data-report-period="month" data-report-presentation="<?= $nativeDashboardState('month') ?>" class="stat-desc text-sm font-medium opacity-80">
                        <?= sprintf(DASHBOARD_MONTHLY_HOURS_PROGRESS, $nativeDashboardValue(formatHoursAsHHMM($totalHoursThisMonth), 'month'), formatHoursAsHHMM($workingHoursThisMonth)) ?>
                    </div>
                </div>
                <div class="stat bg-gradient-to-br from-teal-500 to-teal-600 rounded-box shadow-lg">
                    <div class="stat-figure opacity-70">
                        <i class="fas fa-chart-line fa-3x"></i>
                    </div>
                    <div class="stat-title text-lg font-semibold opacity-80" style="white-space: normal;"><?= DASHBOARD_AVERAGE_DAILY_HOURS ?></div>
                    <div data-report-period="month" data-report-presentation="<?= $nativeDashboardState('month') ?>" class="stat-value"><?= $nativeDashboardValue(formatHoursAsHHMM($averageDailyHours), 'month') ?></div>
                    <div data-report-period="month" data-report-presentation="<?= $nativeDashboardState('month') ?>" class="stat-desc text-sm font-medium opacity-80">
                        <?= $nativeDashboardState('month') !== 'current' ? DASHBOARD_REPORT_REVIEW_HINT : sprintf(DASHBOARD_WORKED_DAYS_THIS_MONTH, $workedDays) ?>
                    </div>
                </div>
                <div class="stat bg-gradient-to-br from-teal-400 to-teal-500 rounded-box shadow-lg">
                    <div class="stat-figure opacity-70">
                        <i class="fas fa-tachometer-alt fa-3x"></i>
                    </div>
                    <div class="stat-title text-lg font-semibold opacity-80" style="white-space: normal;">
                        <?= DASHBOARD_PRODUCTIVITY_SCORE ?>
                        <span class="info-tooltip">
                            <i class="fas fa-info-circle"></i>
                            <span class="tooltiptext"><?= nl2br(DASHBOARD_PRODUCTIVITY_SCORE_INFO) ?></span>
                        </span>
                    </div>
                    <div data-report-period="month" data-report-presentation="<?= $nativeDashboardState('month') ?>" class="stat-value"><?= $nativeDashboardValue(number_format($productivityScore, 1) . '%', 'month') ?></div>
                </div>
            </div>
        </div>

        <!-- Calendar Section -->
        <div class="card bg-base-100 shadow-xl mb-8">
            <div class="card-body">
                <h3 class="card-title text-2xl mb-6"><?= DASHBOARD_CALENDAR ?></h3>
                <div class="flex justify-between mb-6">
                    <a id="prevWeekBtn" href="<?= h($calendarLink($calendarRange['previous'])) ?>" class="btn btn-primary btn-sm"><i class="fas fa-arrow-left mr-2"></i><?= BUTTON_PREV_WEEK ?></a>
                    <a id="todayBtn" href="<?= h($calendarLink($calendarRange['today'])) ?>" class="btn btn-secondary btn-sm"><i class="fas fa-calendar-day mr-2"></i><?= BUTTON_TODAY ?></a>
                    <a id="nextWeekBtn" href="<?= h($calendarLink($calendarRange['next'])) ?>" class="btn btn-primary btn-sm"><?= BUTTON_NEXT_WEEK ?><i class="fas fa-arrow-right ml-2"></i></a>
                </div>
                <p id="calendarLoadStatus" class="text-sm opacity-70 mb-3" role="status"><span id="calendarLoadStatusText"><?= h(DASHBOARD_CALENDAR_LOADING) ?></span> <a class="link" href="attendance.php"><?= h(DASHBOARD_CALENDAR_FALLBACK) ?></a></p>
                <noscript><p class="text-sm opacity-70 mb-3"><?= h(DASHBOARD_CALENDAR_NO_SCRIPT) ?></p></noscript>
                <div id="calendar" class="calendar-container"></div>
            </div>
        </div>
    </div>

    <!-- Schedule Modal -->
    <div class="modal" id="scheduleModal">
        <div class="modal-box">
            <h3 class="font-bold text-lg" id="scheduleModalLabel"><?= MODAL_TITLE_SCHEDULE ?></h3>
            <p class="py-4">
                <strong><?= FORM_START ?>:</strong> <span id="startTime"></span><br>
                <strong><?= FORM_END ?>:</strong> <span id="endTime"></span><br>
                <strong><?= FORM_DESCRIPTION ?>:</strong> <span id="eventDescription"></span><br>
                <strong><?= FORM_LOCATION ?>:</strong> <span id="eventLocation"></span>
            </p>
            <div class="modal-action">
                <button class="btn" onclick="closeModal()"><?= BUTTON_CLOSE ?></button>
            </div>
        </div>
    </div>

    <script>
        function formatDate(date) {
            let day = ("0" + date.getDate()).slice(-2);
            let month = ("0" + (date.getMonth() + 1)).slice(-2);
            let year = date.getFullYear();
            return day + "." + month + "." + year;
        }

        function showModal() {
            document.getElementById('scheduleModal').classList.add('modal-open');
        }

        function closeModal() {
            document.getElementById('scheduleModal').classList.remove('modal-open');
        }

        // Representation only: do not leave a blank or partially initialized calendar.
        const calendarStatus = document.getElementById('calendarLoadStatus');
        const calendarStatusText = document.getElementById('calendarLoadStatusText');
        const calendarRoot = document.getElementById('calendar');
        let calendar = null;
        try {
        const Calendar = globalThis.tui?.Calendar;
        if (typeof Calendar !== 'function') { throw new Error('Calendar unavailable'); }
        calendar = new Calendar('#calendar', {
            defaultView: 'week',
            useCreationPopup: false,
            useDetailPopup: false,
            isReadOnly: true,
            week: {
                dayNames: ['<?= SUNDAY ?>', '<?= MONDAY ?>', '<?= TUESDAY ?>', '<?= WEDNESDAY ?>', '<?= THURSDAY ?>', '<?= FRIDAY ?>', '<?= SATURDAY ?>'],
                startDayOfWeek: 1,
                workweek: false,
                hourStart: 6,
                hourEnd: 22,
                taskView: false,
                eventView: ['allday', 'time']
            },
            month: {
                visibleWeeksCount: 0 // Hide the month view completely
            },
            template: {
                allday: function(event) {
                    // Template strings are HTML; cached holiday names are text.
                    const label = document.createElement('span');
                    label.textContent = event.title;
                    return label.outerHTML;
                },
                time: function(event) {
                    const start = new Date(event.start);
                    const end = new Date(event.end);
                    const startTime = start.getHours().toString().padStart(2, '0') + ':' + start.getMinutes().toString().padStart(2, '0');
                    const endTime = end.getHours().toString().padStart(2, '0') + ':' + end.getMinutes().toString().padStart(2, '0');
                    return `<span class="event-time">${startTime} - ${endTime}</span> <span class="event-title">${event.title}</span>`;
                }
            },
            taskView: false,
            milestone: {
                visible: false
            },
            timezone: {
                zones: [{
                    timezoneName: 'Europe/Berlin',
                    displayLabel: 'Berlin',
                    tooltip: 'Europe/Berlin'
                }]
            },
            disableClick: true,
            disableDblClick: true,
        });

        // Server-rendered navigation reloads both bookings and cached holidays
        // for the same selected week, including an empty week and browser Back.
        // TOAST anchors its week to browser-local calendar fields, not a Berlin instant.
        calendar.setDate(new Date(<?= json_encode($calendarRange['start']->format('Y-m-d') . 'T12:00:00') ?>));
        const events = <?= json_encode($events, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        calendar.createEvents(events);

        calendar.on('clickEvent', function(event) {
            let startDate = new Date(event.event.start);
            let endDate = new Date(event.event.end);

            const isAbsence = event.event.isAllday;
            document.getElementById('startTime').textContent = formatDate(startDate) + (isAbsence ? '' : " " + startDate.toLocaleTimeString());
            document.getElementById('endTime').textContent = formatDate(endDate) + (isAbsence ? '' : " " + endDate.toLocaleTimeString());
            document.getElementById('eventDescription').textContent = event.event.title;
            document.getElementById('eventLocation').textContent = event.event.location || '-';

            showModal();
        });

        if (calendarStatus) { calendarStatus.hidden = true; }
        } catch {
            try { if (calendar && typeof calendar.destroy === 'function') { calendar.destroy(); } } catch {}
            try { if (calendarRoot) { calendarRoot.replaceChildren(); } } catch {}
            if (calendarStatusText) { calendarStatusText.textContent = <?= json_encode(DASHBOARD_CALENDAR_UNAVAILABLE, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>; }
            if (calendarStatus) { calendarStatus.hidden = false; }
        }

        // Additional styles for calendar events
        const style = document.createElement('style');
        style.textContent = `
        .toastui-calendar-event-time {
            color: #ffffff !important;
        }
        .event-time {
            font-weight: bold;
            margin-right: 5px;
        }
        .event-title {
            font-style: italic;
        }
    `;
        document.head.appendChild(style);
    </script>

</body>

</html>
