<?php

// Explicit CLI-server router only, never a production bootstrap or repo docroot.
if (PHP_SAPI !== 'cli-server' || ! in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    || ! in_array($_SERVER['HTTP_HOST'] ?? '', ['127.0.0.1:18090', 'localhost:18090'], true)) {
    http_response_code(404);
    exit;
}

use App\Fixtures\LocalWebFixture;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

umask(0077);
$root = dirname(__DIR__, 2);
require dirname(__DIR__).'/vendor/autoload.php';

try {
    $manifest = getenv('CHRONO_LOCAL_WEB_FIXTURE_MANIFEST');
    $fixture = LocalWebFixture::fromManifest(is_string($manifest) ? $manifest : '', $root);
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $assets = [
        '/assets/kolibri_icon.png' => [$root.'/assets/kolibri_icon.png', 'image/png'],
        '/assets/vendor/tabler/1.7.1/tabler.min.css' => [$root.'/framework/public/assets/vendor/tabler/1.7.1/tabler.min.css', 'text/css; charset=UTF-8'],
        '/site.webmanifest' => [$root.'/framework/public/site.webmanifest', 'application/manifest+json'],
        '/assets/vendor/chartjs/4.6.1/chart.umd.min.js' => [$root.'/framework/public/assets/vendor/chartjs/4.6.1/chart.umd.min.js', 'text/javascript; charset=UTF-8'],
        '/vendor/fullcalendar/7.1.3/all/global.js' => [$root.'/framework/public/vendor/fullcalendar/7.1.3/all/global.js', 'text/javascript; charset=UTF-8'],
        '/vendor/fullcalendar/7.1.3/themes/classic/global.js' => [$root.'/framework/public/vendor/fullcalendar/7.1.3/themes/classic/global.js', 'text/javascript; charset=UTF-8'],
        '/vendor/fullcalendar/7.1.3/locales/de/global.js' => [$root.'/framework/public/vendor/fullcalendar/7.1.3/locales/de/global.js', 'text/javascript; charset=UTF-8'],
        '/vendor/fullcalendar/7.1.3/locales/zh-tw/global.js' => [$root.'/framework/public/vendor/fullcalendar/7.1.3/locales/zh-tw/global.js', 'text/javascript; charset=UTF-8'],
        '/vendor/fullcalendar/7.1.3/skeleton.css' => [$root.'/framework/public/vendor/fullcalendar/7.1.3/skeleton.css', 'text/css; charset=UTF-8'],
        '/vendor/fullcalendar/7.1.3/themes/classic/theme.css' => [$root.'/framework/public/vendor/fullcalendar/7.1.3/themes/classic/theme.css', 'text/css; charset=UTF-8'],
        '/vendor/fullcalendar/7.1.3/themes/classic/palette.css' => [$root.'/framework/public/vendor/fullcalendar/7.1.3/themes/classic/palette.css', 'text/css; charset=UTF-8'],
        '/assets/js/chrono-calendar.js' => [$root.'/framework/public/assets/js/chrono-calendar.js', 'text/javascript; charset=UTF-8'],
    ];
    // Keep this synthetic browser fixture on the same local files as Blade.
    foreach (['main', 'app_ui', 'tokens', 'base', 'chrono-date-fields', 'chrono-records', 'chrono-workspace', 'supervisor_ui', 'terminal_ui', 'vacation_ui'] as $name) {
        $css = '/assets/css/'.$name.'.css';
        $assets[$css] = [$root.'/framework/public'.$css, 'text/css; charset=UTF-8'];
    }
    foreach (['main', 'attendance', 'chrono-local-web', 'chrono-date-fields', 'chrono-navigation', 'chrono-admin', 'chrono-admin-users'] as $name) {
        $js = '/assets/js/'.$name.'.js';
        $assets[$js] = [$root.'/framework/public'.$js, 'text/javascript; charset=UTF-8'];
    }
    foreach (['brand/app-icon-192', 'brand/app-icon-512', 'brand/favicon-16', 'brand/favicon-32', 'brand/apple-touch-icon',
        'illustrations/day-complete', 'illustrations/focus-work', 'illustrations/calm-break'] as $name) {
        $png = '/assets/'.$name.'.png';
        $assets[$png] = [$root.'/framework/public'.$png, 'image/png'];
    }
    foreach (['scene-clock', 'scene-sign-in', 'scene-planning', 'scene-contactless'] as $name) {
        $scene = '/assets/illustrations/'.$name.'.webp';
        $assets[$scene] = [$root.'/framework/public'.$scene, 'image/webp'];
    }
    foreach (['time', 'leave', 'team', 'review', 'terminal', 'settings'] as $name) {
        $illustration = '/assets/illustrations/ui-'.$name.'.webp';
        $assets[$illustration] = [$root.'/framework/public'.$illustration, 'image/webp'];
    }
    if (is_string($path) && isset($assets[$path]) && in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
        if (! is_file($assets[$path][0]) || ! is_readable($assets[$path][0])) {
            throw new RuntimeException('A required preview asset is unavailable.');
        }
        header('Content-Type: '.$assets[$path][1]);
        header('X-Content-Type-Options: nosniff');
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            if (@readfile($assets[$path][0]) === false) {
                throw new RuntimeException('A required preview asset could not be served.');
            }
        }
        exit;
    }
    if (! in_array($path, ['/', '/index.php', '/attendance.php', '/adjustments.php', '/get_time_records.php', '/save.php', '/work_models.php', '/history.php', '/supervisor.php', '/dashboard.php', '/contract_time_preview.php', '/export_csv.php', '/settings.php', '/admin.php', '/get_user.php', '/terminals.php', '/download.php', '/login.php', '/register.php', '/logout.php'], true)) {
        http_response_code(410);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Not available in the synthetic local preview.';
        exit;
    }
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $fixture->configure($app);
    $request = Request::capture();
    $response = $kernel->handle($request);
    $response->send();
    $kernel->terminate($request, $response);
} catch (Throwable) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Synthetic local preview unavailable.';
}
exit;
