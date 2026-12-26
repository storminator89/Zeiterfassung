<?php
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/config.php';

$strictAppUi = $strictAppUi ?? false;
$theme_mode = $theme_mode ?? ($_COOKIE['theme'] ?? 'light');

if (isset($_GET['lang'])) {
    $_SESSION['lang'] = valid_language($_GET['lang']);
}

$lang = $_SESSION['lang'] ?? 'de';
require_once "languages/$lang.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}
require_once 'functions.php';

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];

// Keep the configured connection with audit context.

$kolibri_icon = 'assets/brand/app-icon-192.png?v=chrono-q1';
$attendanceSnapshot = attendance_status($conn, (int)$user_id);
$attendanceState = $attendanceSnapshot['state'];
$attendanceLabels = ['absent' => 'Nicht angemeldet', 'working' => 'Arbeitszeit läuft', 'paused' => 'Pause läuft'];
?>

<!DOCTYPE html>
<html lang="<?= $lang ?>" data-theme="auto">

<head>
    <meta name="csrf-token" content="<?= h($_SESSION['csrf_token']) ?>">
    <script src="assets/js/security.js"></script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= TITLE ?></title>

    <link rel="icon" href="assets/brand/favicon-32.png?v=chrono-q1" type="image/png">
    <link href="https://cdn.jsdelivr.net/npm/daisyui@3.9.4/dist/full.css" integrity="sha384-4Qs/mIQb5GwPcwji6XaJ13KKUQBHdxy1lUIOyYdw5ZtIpFffnfv+pDddDJXAISSq" crossorigin="anonymous" rel="stylesheet" type="text/css" />
    <?php if (!$strictAppUi): ?><script src="https://cdn.tailwindcss.com"></script><?php endif; ?>
    <?php if (!$strictAppUi): ?><script src="https://code.jquery.com/jquery-3.7.1.min.js"></script><?php endif; ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Source+Sans+Pro:wght@400;600&display=swap" rel="stylesheet">
    <?php if (!$strictAppUi): ?><script src="https://cdnjs.cloudflare.com/ajax/libs/moment.js/2.29.1/moment.min.js"></script><?php endif; ?>
    <?php if (!$strictAppUi): ?><script src="https://cdnjs.cloudflare.com/ajax/libs/moment.js/2.29.1/locale/de.js"></script><?php endif; ?>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/themes/material_blue.css">
    <?php if (!$strictAppUi): ?><script src="https://cdn.jsdelivr.net/npm/flatpickr"></script><?php endif; ?>
    <?php if (!$strictAppUi): ?><script src="https://cdn.jsdelivr.net/npm/flatpickr/dist/l10n/de.js"></script><?php endif; ?>
    <!-- SweetAlert2 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <!-- SweetAlert2 JS -->
    <?php if (!$strictAppUi): ?><script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script><?php endif; ?>

    <!-- Shepherd.js für die Tour -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/shepherd.js@10.0.1/dist/css/shepherd.css"/>
    <?php if (!$strictAppUi): ?><script src="https://cdn.jsdelivr.net/npm/shepherd.js@10.0.1/dist/js/shepherd.min.js"></script><?php endif; ?>

    <link rel="stylesheet" type="text/css" href="./assets/css/main.css">
    <?php if ($strictAppUi): ?><link rel="stylesheet" href="assets/css/app_ui.css"><?php endif; ?>
    <script src="./assets/js/main.js" defer></script>
    <script src="./assets/js/attendance.js" defer></script>
    <script>
        // Add this line before the tailwind config
        const currentLang = '<?= $lang ?>';

        if (typeof tailwind !== 'undefined') tailwind.config = {
            darkMode: 'media',
            daisyui: {
                themes: ["light", "dark"],
            },
        }
    </script>
    <style>
        @media (max-width: 640px) {
            .table {
                font-size: 0.8rem;
            }

            .table th,
            .table td {
                padding: 0.5rem;
            }

            .input,
            .select {
                font-size: 0.8rem;
                padding: 0.3rem;
            }
        }

        .flatpickr-calendar {
            z-index: 9999 !important;
        }

        .editable-datetime {
            cursor: pointer;
        }

        /* Styles for the time records table */
        .summary-row {
            border-bottom: 1px solid #eee;
        }

        .summary-row:hover {
            background-color: rgba(0,0,0,0.05);
        }

        .rotate-90 {
            transform: rotate(90deg);
        }

        .details-row {
            background-color: rgba(0,0,0,0.02);
        }

        .details-row table {
            margin: 0;
            background: transparent;
        }

        .details-row td {
            border-top: none;
        }

        /* Ensure proper spacing in nested table */
        .details-row .table th,
        .details-row .table td {
            padding: 0.75rem;
        }

        /* Add subtle divider between days */
        .summary-row {
            border-top: 2px solid #eee;
        }

        /* Improved table styles */
        .summary-row {
            position: relative;
        }

        .summary-row:hover .fa-chevron-right {
            color: var(--primary);
            transform: scale(1.1);
        }

        .summary-row .fa-chevron-right {
            transition: all 0.2s ease-in-out;
        }

        .rotate-90 {
            transform: rotate(90deg) !important;
        }

        .details-row {
            background: linear-gradient(to right, var(--primary-content/0.02), transparent);
        }

        /* Improved input styles */
        .input-bordered {
            transition: all 0.2s ease-in-out;
            border-width: 2px;
        }

        .input-bordered:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 2px var(--primary/0.1);
        }

        /* Highlight animation */
        @keyframes highlight {
            0% { background-color: var(--primary/0.1); }
            100% { background-color: transparent; }
        }

        .highlight {
            animation: highlight 1s ease-out;
        }

        /* Improved button styles */
        .edit-datetime-btn {
            opacity: 0;
            transition: all 0.2s ease-in-out;
        }

        tr:hover .edit-datetime-btn {
            opacity: 1;
        }

        .btn-ghost:hover {
            background-color: var(--primary/0.1);
            color: var(--primary);
        }

        /* Responsive improvements */
        @media (max-width: 640px) {
            .table {
                font-size: 0.875rem;
            }

            .table td {
                padding: 0.75rem 0.5rem;
            }

            .details-row .table td {
                padding: 0.5rem 0.25rem;
            }
        }

        /* Accessibility improvements */
        .summary-row:focus-visible {
            outline: 2px solid var(--primary);
            outline-offset: -2px;
        }

        /* Loading state */
        .loading-overlay {
            position: absolute;
            inset: 0;
            background: var(--base-100/0.8);
            display: flex;
            justify-content: center;
            align-items: center;
            backdrop-filter: blur(2px);
        }

        /* Tooltip styles */
        [data-tooltip] {
            position: relative;
        }

        [data-tooltip]:hover::before {
            content: attr(data-tooltip);
            position: absolute;
            bottom: 100%;
            left: 50%;
            transform: translateX(-50%);
            padding: 0.5rem;
            background: var(--base-content);
            color: var(--base-100);
            border-radius: 0.25rem;
            font-size: 0.75rem;
            white-space: nowrap;
            z-index: 10;
        }

        /* Updated Sidebar Styles */
        .sidebar {
            height: 100vh;
            width: 250px;
            position: fixed;
            left: 0;
            top: 0;
            background: var(--base-300);
            transition: transform 0.3s ease;
            z-index: 100;
            border-right: 1px solid var(--base-content/0.1);
        }

        .sidebar.collapsed {
            transform: translateX(-250px);
        }

        .main-content {
            margin-left: 250px;
            transition: margin-left 0.3s ease;
            padding: 1rem;
            padding-top: 4rem;
        }

        .main-content.expanded {
            margin-left: 0;
        }

        .navbar {
            position: fixed;
            top: 0;
            right: 0;
            width: calc(100% - 250px);
            transition: width 0.3s ease, margin-left 0.3s ease;
            background: var(--base-300);
            border-bottom: 1px solid var(--base-content/0.1);
            z-index: 50;
        }

        .navbar.expanded {
            width: 100% !important;
            margin-left: 0;
        }

        /* Remove media query that was auto-collapsing on mobile */
        @media (max-width: 768px) {
            .main-content {
                transition: margin-left 0.3s ease;
            }
        }
    </style>
</head>

<body class="<?= $strictAppUi ? 'chrono-local-ui' : '' ?>" data-attendance-state="<?= h($attendanceState) ?>" data-attendance-user="<?= (int)$user_id ?>" data-attendance-record="<?= $attendanceSnapshot['record_id'] === null ? '' : (int)$attendanceSnapshot['record_id'] ?>">
    <!-- Sidebar -->
    <div class="sidebar chrono-sidebar" id="sidebar">
        <div class="sidebar-shell">
            <div class="sidebar-brand">
                <div class="sidebar-brand-row"><span class="sidebar-brand-mark"><img src="assets/brand/app-icon-192.png?v=chrono-q1" alt="" aria-hidden="true"></span><span>Quodara Chrono</span></div>
                <button type="button" class="sidebar-close" id="sidebar-close"><span><?= h(NAV_MENU_CLOSE) ?></span><i class="fas fa-times" aria-hidden="true"></i></button>
            </div>
            <nav class="sidebar-navigation" aria-label="<?= h(NAV_MAIN_MENU) ?>">
                <section class="sidebar-group" aria-labelledby="sidebar-work-label">
                    <h2 class="sidebar-heading" id="sidebar-work-label"><?= h(NAV_SECTION_WORK) ?></h2>
                    <div class="sidebar-items">
                        <a href="index.php" class="sidebar-link <?= in_array(basename($_SERVER['PHP_SELF']), ['index.php', 'attendance.php'], true) ? 'active' : '' ?>"<?= in_array(basename($_SERVER['PHP_SELF']), ['index.php', 'attendance.php'], true) ? ' aria-current="page"' : '' ?>>
                            <i class="fas fa-home w-6" aria-hidden="true"></i>
                            <span><?= NAV_HOME ?></span>
                        </a>
                        <a href="dashboard.php" class="sidebar-link <?= basename($_SERVER['PHP_SELF']) === 'dashboard.php' ? 'active' : '' ?>"<?= basename($_SERVER['PHP_SELF']) === 'dashboard.php' ? ' aria-current="page"' : '' ?>>
                            <i class="fas fa-tachometer-alt w-6" aria-hidden="true"></i>
                            <span><?= NAV_DASHBOARD ?></span>
                        </a>
                        <a href="adjustments.php" class="sidebar-link <?= basename($_SERVER['PHP_SELF']) === 'adjustments.php' ? 'active' : '' ?>"<?= basename($_SERVER['PHP_SELF']) === 'adjustments.php' ? ' aria-current="page"' : '' ?>><i class="fas fa-pen-to-square w-6" aria-hidden="true"></i><span>Korrekturanträge</span></a>
                        <a href="work_models.php" class="sidebar-link <?= basename($_SERVER['PHP_SELF']) === 'work_models.php' ? 'active' : '' ?>"<?= basename($_SERVER['PHP_SELF']) === 'work_models.php' ? ' aria-current="page"' : '' ?>><i class="fas fa-business-time w-6" aria-hidden="true"></i><span>Arbeitszeitmodelle</span></a>
                        <a href="history.php" class="sidebar-link <?= basename($_SERVER['PHP_SELF']) === 'history.php' ? 'active' : '' ?>"<?= basename($_SERVER['PHP_SELF']) === 'history.php' ? ' aria-current="page"' : '' ?>><i class="fas fa-history w-6" aria-hidden="true"></i><span>Änderungshistorie</span></a>
                    </div>
                </section>
                <?php if ($user_role === 'supervisor' || $user_role === 'admin') : ?>
                <section class="sidebar-group" aria-labelledby="sidebar-team-label">
                    <h2 class="sidebar-heading" id="sidebar-team-label"><?= h(NAV_SECTION_TEAM) ?></h2>
                    <div class="sidebar-items">
                        <a href="supervisor.php" class="sidebar-link <?= basename($_SERVER['PHP_SELF']) === 'supervisor.php' ? 'active' : '' ?>"<?= basename($_SERVER['PHP_SELF']) === 'supervisor.php' ? ' aria-current="page"' : '' ?>>
                            <i class="fas fa-user-tie w-6" aria-hidden="true"></i>
                            <span><?= NAV_SUPERVISOR ?></span>
                        </a>
                    </div>
                </section>
                <?php endif; ?>
                <?php if ($user_role === 'admin') : ?>
                <section class="sidebar-group" aria-labelledby="sidebar-admin-label">
                    <h2 class="sidebar-heading" id="sidebar-admin-label"><?= h(NAV_SECTION_ADMIN) ?></h2>
                    <div class="sidebar-items">
                        <a href="admin.php" class="sidebar-link <?= basename($_SERVER['PHP_SELF']) === 'admin.php' ? 'active' : '' ?>"<?= basename($_SERVER['PHP_SELF']) === 'admin.php' ? ' aria-current="page"' : '' ?>>
                            <i class="fas fa-user-shield w-6" aria-hidden="true"></i>
                            <span>Admin</span>
                        </a>
                        <a href="terminals.php" class="sidebar-link <?= basename($_SERVER['PHP_SELF']) === 'terminals.php' ? 'active' : '' ?>"<?= basename($_SERVER['PHP_SELF']) === 'terminals.php' ? ' aria-current="page"' : '' ?>><i class="fas fa-desktop w-6" aria-hidden="true"></i><span>Praxis-Terminals</span></a>
                    </div>
                </section>
                <?php endif; ?>
                <section class="sidebar-group sidebar-account" aria-labelledby="sidebar-account-label">
                    <h2 class="sidebar-heading" id="sidebar-account-label"><?= h(NAV_SECTION_ACCOUNT) ?></h2>
                    <div class="sidebar-items">
                        <a href="settings.php" class="sidebar-link <?= basename($_SERVER['PHP_SELF']) === 'settings.php' ? 'active' : '' ?>"<?= basename($_SERVER['PHP_SELF']) === 'settings.php' ? ' aria-current="page"' : '' ?>>
                            <i class="fas fa-cog w-6" aria-hidden="true"></i>
                            <span><?= NAV_SETTINGS ?></span>
                        </a>
                        <button type="button" class="sidebar-link w-full" onclick="showAboutModal()">
                            <i class="fas fa-info-circle w-6" aria-hidden="true"></i>
                            <span><?= NAV_ABOUT ?></span>
                        </button>
                        <form action="logout.php" method="post">
                            <?= csrf_field() ?>
                            <button type="submit" class="sidebar-link w-full">
                                <i class="fas fa-sign-out-alt w-6" aria-hidden="true"></i>
                                <span><?= NAV_LOGOUT ?></span>
                            </button>
                        </form>
                    </div>
                </section>
            </nav>
        </div>
    </div>

    <!-- Top navbar -->
    <div class="navbar fixed top-0 right-0 z-50" style="width: calc(100% - 250px);" id="navbar">
    <div class="navbar-start">
        <button id="sidebar-toggle" type="button" class="btn btn-ghost btn-circle" aria-label="Menü öffnen oder schließen" aria-controls="sidebar" aria-expanded="true">
            <i class="fas fa-bars"></i>
        </button>
    </div>
    <div class="navbar-center"> <!-- Changed from navbar-end -->
        <div class="flex items-center gap-2">
            <img src="<?= $kolibri_icon ?>" alt="Time Tracking" class="h-8 w-8">
            <span class="text-xl font-semibold whitespace-nowrap"><?= TITLE ?></span> <!-- Added whitespace-nowrap -->
        </div>
    </div>
    <div class="navbar-end">
        <div id="timer" data-attendance-status class="hidden lg:inline-block text-sm mr-3" role="status" aria-live="polite"><?= h($attendanceLabels[$attendanceState]) ?></div>
        <div class="hidden lg:flex items-center gap-2 mr-3" aria-label="Arbeitszeit buchen">
            <button id="startButton" type="button" data-attendance-action="start" class="btn btn-primary btn-sm" <?= $attendanceState !== 'absent' ? 'hidden' : '' ?>><i class="fas fa-sign-in-alt"></i><span>Kommen</span></button>
            <button id="pauseStartButton" type="button" data-attendance-action="pause_start" class="btn btn-outline btn-sm" <?= $attendanceState !== 'working' ? 'hidden' : '' ?>><i class="fas fa-pause"></i><span>Pause</span></button>
            <button id="pauseEndButton" type="button" data-attendance-action="pause_end" class="btn btn-outline btn-sm" <?= $attendanceState !== 'paused' ? 'hidden' : '' ?>><i class="fas fa-play"></i><span>Pause beenden</span></button>
            <button id="endButton" type="button" data-attendance-action="end" class="btn btn-secondary btn-sm" <?= $attendanceState === 'absent' ? 'hidden' : '' ?>><i class="fas fa-sign-out-alt"></i><span>Gehen</span></button>
        </div>
        <label class="swap swap-rotate mr-4">
            <input type="checkbox" id="theme-toggle" aria-label="Dunkles Design umschalten" />
            <svg class="swap-on fill-current w-6 h-6" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">
                <path d="M5.64,17l-.71.71a1,1,0,0,0,0,1.41,1,1,0,0,0,1.41,0l.71-.71A1,1,0,0,0,5.64,17ZM5,12a1,1,0,0,0-1-1H3a1,1,0,0,0,0,2H4A1,1,0,0,0,5,12Zm7-7a1,1,0,0,0,1-1V3a1,1,0,0,0-2,0V4A1,1,0,0,0,12,5ZM5.64,7.05a1,1,0,0,0,.7.29,1,1,0,0,0,.71-.29,1,1,0,0,0,0-1.41l-.71-.71A1,1,0,0,0,4.93,6.34Zm12,.29a1,1,0,0,0,.7-.29l.71-.71a1,1,0,1,0-1.41-1.41L17,5.64a1,1,0,0,0,0,1.41A1,1,0,0,0,17.66,7.34ZM21,11H20a1,1,0,0,0,0,2h1a1,1,0,0,0,0-2Zm-9,8a1,1,0,0,0-1,1v1a1,1,0,0,0,2,0V20A1,1,0,0,0,12,19ZM18.36,17A1,1,0,0,0,17,18.36l.71.71a1,1,0,0,0,1.41,0,1,1,0,0,0,0-1.41ZM12,6.5A5.5,5.5,0,1,0,17.5,12,5.51,5.51,0,0,0,12,6.5Zm0,9A3.5,3.5,0,1,1,15.5,12,3.5,3.5,0,0,1,12,15.5Z" />
            </svg>
            <svg class="swap-off fill-current w-6 h-6" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">
                <path d="M21.64,13a1,1,0,0,0-1.05-.14,8.05,8.05,0,0,1-3.37.73A8.15,8.15,0,0,1,9.08,5.49a8.59,8.59,0,0,1,.25-2A1,1,0,0,0,8,2.36,10.14,10.14,0,1,0,22,14.05,1,1,0,0,0,21.64,13Zm-9.5,6.69A8.14,8.14,0,0,1,7.08,5.22v.27A10.15,10.15,0,0,0,17.22,15.63a9.79,9.79,0,0,0,2.1-.22A8.11,8.11,0,0,1,12.14,19.73Z" />
            </svg>
        </label>
        <?php if (!$strictAppUi): ?><button id="tourButton" class="btn btn-ghost btn-circle" title="<?= TOUR_START ?>">
            <i class="fas fa-question-circle"></i>
        </button><?php endif; ?>
    </div>
</div>

    <!-- About Modal -->
    <dialog id="aboutModal" class="modal">
        <div class="modal-box">
            <h3 class="font-bold text-lg">Über Quodara Chrono</h3>
            <p class="py-4">Quodara Chrono ist eine umfassende Zeiterfassungssoftware, die entwickelt wurde, um Ihre Arbeitszeiten effizient zu verwalten und zu verfolgen. Mit benutzerfreundlichen Funktionen und einem intuitiven Design hilft es Ihnen, Ihre Produktivität zu maximieren.</p>
            <div class="modal-action">
                <button class="btn" onclick="closeAboutModal()">Schließen</button>
            </div>
        </div>
    </dialog>

    <p id="attendance-message" class="attendance-feedback text-sm" role="status" aria-live="polite"></p>

    <!-- Main content wrapper -->
    <div id="main-content" class="main-content">
        <div id="report-finality-notice" class="alert alert-warning mb-4" role="alert" <?= empty($reportAbsenceConflicts) ? 'hidden' : '' ?>>
            <span data-report-finality-message><strong>Klärung offen: Arbeitszeit überschneidet sich mit ganztägiger Abwesenheit.</strong>
            Betroffene Tages- und Zeitraumssummen sind bis zur manuellen Klärung nicht abschließend und nicht zur Abrechnung geeignet.
            Tatsächliche Arbeits- und Pausenzeiten sowie Gutschriften bleiben unverändert sichtbar; nichts wurde automatisch gelöscht oder gekürzt.
            Bitte über einen Korrekturantrag mit Freigabe durch eine andere berechtigte Person klären.</span>
            <a class="link" href="adjustments.php">Korrekturanträge</a>
        </div>
        <?php if (!empty($reportInvalidRecords)): ?>
        <?php require_once __DIR__.'/lib/own_invalid_record_links.php';$ownQualityLinks=own_invalid_record_links($reportInvalidRecords,$records??[],(int)$_SESSION['user_id']); ?>
        <div class="alert alert-warning mb-4" role="alert">
            <div><p><strong>Datenqualität: <?= count($reportInvalidRecords) ?> ungültige eigene Zeiteinträge.</strong>
            Arbeitszeit-, Überstunden- und Berichtssummen sind unvollständig und nicht zur Abrechnung geeignet; auch die Kalenderdarstellung kann unvollständig sein.
            Bitte die betroffenen Einträge in der Arbeitszeitliste über „Korrektur / Storno“ prüfen. Es wurden keine Bestandsdaten geändert.
            <a class="link" href="adjustments.php">Korrekturanträge</a></p>
            <details class="mt-2"><summary class="cursor-pointer font-semibold">Betroffene eigene Einträge direkt prüfen (max. 10)</summary>
                <?php if($ownQualityLinks): ?><ul class="list-disc pl-5 mt-2">
                <?php foreach($ownQualityLinks as $ownQualityId): ?><li><a class="link" target="_blank" rel="noopener noreferrer" href="adjustments.php?record_id=<?= (int)$ownQualityId ?>">Eintrag #<?= (int)$ownQualityId ?> prüfen (neuer Tab)</a></li><?php endforeach; ?>
                </ul><?php else: ?><p class="text-sm mt-2">Keine sichere eigene Datensatz-ID verfügbar. Bitte mit der Verwaltung klären; keine Ersatzbuchung anlegen.</p><?php endif; ?>
                <?php if(count($reportInvalidRecords)>10): ?><p class="text-sm mt-2">Weitere betroffene Einträge sind hier nicht aufgeführt. Die Arbeitszeitliste und der bisherige Korrekturweg bleiben verfügbar.</p><?php endif; ?>
            </details></div>
        </div>
        <?php endif; ?>
        <!-- Your existing content goes here -->

    <script>
        // Function to show the About modal
        function showAboutModal() {
            document.getElementById('aboutModal').showModal();
        }

        // Function to close the About modal
        function closeAboutModal() {
            document.getElementById('aboutModal').close();
        }

        // ... your existing JavaScript ...
    </script>

    <script>
        function showAboutModal() {
            document.getElementById('aboutModal').showModal();
        }

        // Theme toggle functionality
        const themeToggle = document.getElementById('theme-toggle');
        const html = document.documentElement;

        // Storage may be blocked or full. Keep this document usable without
        // claiming the preference was persisted across navigation.
        const chronoPreferenceFallback = new Map();
        function chronoReadPreference(key) {
            if (chronoPreferenceFallback.has(key)) {
                return chronoPreferenceFallback.get(key);
            }
            try { return window.localStorage.getItem(key); } catch (_) { return null; }
        }
        function chronoWritePreference(key, value) {
            chronoPreferenceFallback.set(key, value);
            try {
                window.localStorage.setItem(key, value);
                chronoPreferenceFallback.delete(key);
            } catch (_) { /* Document-local preference only. */ }
        }

        // Function to set the theme
        function setTheme(theme) {
            // Keep the existing browser preference key/precedence, but do not
            // confuse the raw System choice with a renderable DaisyUI theme.
            const preference = ['light', 'dark', 'system'].includes(theme) ? theme : 'light';
            const resolved = preference === 'system'
                ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
                : preference;
            html.setAttribute('data-theme', resolved);
            chronoWritePreference('theme', preference);
            themeToggle.checked = resolved === 'dark';
            // Settings must show the same raw browser choice, not a stale
            // server-side preference or the resolved System colour.
            const settingsTheme = document.getElementById('theme_mode');
            if (settingsTheme) settingsTheme.value = preference;
        }

        // Check for saved theme preference or use the system preference
        const savedTheme = chronoReadPreference('theme');
        const theme = savedTheme || 'system';

        // Set initial theme
        setTheme(theme);
        themeToggle.checked = html.getAttribute('data-theme') === 'dark';

        // Toggle theme when the checkbox is clicked
        themeToggle.addEventListener('change', () => {
            const newTheme = themeToggle.checked ? 'dark' : 'light';
            setTheme(newTheme);
        });

        // Listen for system theme changes
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', e => {
            const preference = chronoReadPreference('theme');
            if (!preference || preference === 'system') {
                setTheme('system');
                themeToggle.checked = e.matches;
            }
        });

        function updateSettingsVisibility() {
            var settingsDropdown = document.getElementById('settingsDropdown');
            if (settingsDropdown) { // Nullprüfung hinzugefügt
                if (window.innerWidth < 1024) { // 1024px ist der Standardwert für lg in Tailwind
                    settingsDropdown.style.display = 'none';
                } else {
                    settingsDropdown.style.display = 'block';
                }
            }
        }

        // Führe die Funktion beim Laden der Seite aus
        updateSettingsVisibility();

        // Führe die Funktion aus, wenn die Fenstergröße geändert wird
        window.addEventListener('resize', updateSettingsVisibility);

        // Ensure event selection fields are hidden on load
        document.addEventListener('DOMContentLoaded', function() {
            const eventFields = document.querySelector('.event-selection-fields');
            if (eventFields) {
                eventFields.style.display = 'none';
            }
        });

        // Prevent any other scripts from showing the event selection fields

        // Record changes and cancellations are handled by approved correction requests.

        // Sidebar toggle functionality
        const sidebar = document.getElementById('sidebar');
        const navbar = document.getElementById('navbar');
        const mainContent = document.getElementById('main-content');
        const sidebarToggle = document.getElementById('sidebar-toggle');

        function setSidebarCollapsed(collapsed) {
            sidebar.classList.toggle('collapsed', collapsed);
            navbar.classList.toggle('expanded', collapsed);
            mainContent.classList.toggle('expanded', collapsed);
            sidebarToggle.setAttribute('aria-expanded', String(!collapsed));
            sidebar.setAttribute('aria-hidden', String(collapsed));
            sidebar.inert = collapsed;
        }

        function toggleSidebar() {
            const collapsed = !sidebar.classList.contains('collapsed');
            setSidebarCollapsed(collapsed);
            chronoWritePreference('sidebarCollapsed', String(collapsed));
        }

        // Off-canvas links must not remain in the keyboard order on narrow screens.
        setSidebarCollapsed(window.innerWidth <= 768 || chronoReadPreference('sidebarCollapsed') === 'true');
        sidebarToggle.addEventListener('click', toggleSidebar);
        document.getElementById('sidebar-close').addEventListener('click', function() {
            setSidebarCollapsed(true);
            if (sidebarToggle.getClientRects().length > 0 && getComputedStyle(sidebarToggle).visibility === 'visible') {
                sidebarToggle.focus();
            }
        });
        document.addEventListener('click', function(e) {
            if (window.innerWidth <= 768 && !sidebar.contains(e.target) && !sidebarToggle.contains(e.target)) {
                setSidebarCollapsed(true);
            }
        });
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && !sidebar.classList.contains('collapsed') && window.innerWidth <= 768) {
                setSidebarCollapsed(true);
                sidebarToggle.focus();
            }
        });
        window.addEventListener('resize', function() {
            setSidebarCollapsed(window.innerWidth <= 768 || chronoReadPreference('sidebarCollapsed') === 'true');
        });

    </script>

    <?php if (!$strictAppUi): ?><script src="assets/js/tour.js"></script><?php endif; ?>

<!-- Each page closes its own main-content and document. -->
