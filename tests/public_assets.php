<?php

declare(strict_types=1);

use App\Http\PublicAssets;

require_once dirname(__DIR__).'/framework/app/Http/PublicAssets.php';

function expectAssetRejection(Closure $check): void
{
    try {
        $check();
    } catch (LogicException) {
        return;
    }
    throw new RuntimeException('Unexpectedly accepted a missing, unreviewed or linked public file.');
}

$public = dirname(__DIR__).'/framework/public';
PublicAssets::requireWeb($public);
PublicAssets::requireSupervisor($public);
PublicAssets::requireDashboard($public);

$paths = PublicAssets::paths();
foreach ([PublicAssets::CHART, PublicAssets::ICONS, PublicAssets::TABLER, PublicAssets::CALENDAR.'all/global.js'] as $name) {
    if (! in_array($name, $paths, true)) {
        throw new RuntimeException("Unregistered browser asset: $name");
    }
}
foreach (['site.webmanifest', 'assets/css/app_ui.css', 'assets/js/chrono-admin.js'] as $name) {
    if (PublicAssets::versioned($name) !== $name.'?v='.substr(hash_file('sha256', "$public/$name"), 0, 12)) {
        throw new RuntimeException("Cache key mismatch: $name");
    }
}
expectAssetRejection(static fn () => PublicAssets::versioned('unknown.js'));

// Keep the running app untouched. Exercise the guards against a private copy.
$fixture = sys_get_temp_dir().'/chrono-public-'.bin2hex(random_bytes(12));
if (! mkdir($fixture, 0700)) {
    throw new RuntimeException('Cannot open a private fixture directory.');
}
try {
    foreach ($paths as $name) {
        $dest = "$fixture/$name";
        if (! is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0700, true);
        }
        copy("$public/$name", $dest);
    }
    PublicAssets::requireWeb($fixture);
    PublicAssets::requireSupervisor($fixture);
    PublicAssets::requireDashboard($fixture);

    unlink($fixture.'/'.PublicAssets::CHART);
    expectAssetRejection(static fn () => PublicAssets::requireSupervisor($fixture));
    PublicAssets::requireWeb($fixture);
    $script = 'assets/js/chrono-calendar.js';
    file_put_contents("$fixture/$script", 'changed');
    expectAssetRejection(static fn () => PublicAssets::requireDashboard($fixture));
    expectAssetRejection(static fn () => PublicAssets::requireWeb($fixture));
    unlink("$fixture/$script");
    symlink("$public/$script", "$fixture/$script");
    expectAssetRejection(static fn () => PublicAssets::requireWeb($fixture));
} finally {
    $files = new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($fixture);
}
echo "PASS reviewed assets, cache keys, profile boundaries, missing files, digest mismatch and symlinks.\n";
