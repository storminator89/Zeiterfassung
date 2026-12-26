<?php

use App\LegacyDatabase\MemoryOnly;
use App\LegacyDatabase\OfflineFiles;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connectors\SQLiteConnector;

/** CLI rehearsals only. Create the source in memory and adopt a new private copy. */
final readonly class LegacyWriterFixture
{
    private function __construct(private string $directory, private string $digest) {}

    public static function mapping(): array
    {
        $path = dirname(__DIR__, 3).'/docs/framework/schema-map.json';

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function source(array $mapping): PDO
    {
        $pdo = (new SQLiteConnector)->connect(['database' => ':memory:', 'busy_timeout' => 5000]);
        $build = require dirname(__DIR__, 2).'/database/fixtures/legacy_v2.php';
        $build($pdo, $mapping, true);

        return $pdo;
    }

    public static function adopt(Kernel $kernel, PDO $source): self
    {
        MemoryOnly::connection($source);
        $directory = sys_get_temp_dir().'/chrono-writer-'.bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('Cannot create private fixture directory.');
        }
        // Also remove our own copies if a CLI rehearsal exits early.
        register_shutdown_function(static function () use ($directory): void {
            foreach (['target.sqlite-journal', 'target.sqlite-shm', 'target.sqlite-wal', 'target.sqlite', 'backup.sqlite', 'original.sqlite'] as $name) {
                $file = $directory.'/'.$name;
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        });

        $original = $directory.'/original.sqlite';
        $target = $directory.'/target.sqlite';
        $backup = $directory.'/backup.sqlite';
        $source->exec('VACUUM INTO '.$source->quote($original));
        $digest = hash_file('sha256', $original);
        if (!$digest || !copy($original, $target) || !copy($original, $backup)
            || $kernel->call('chrono:legacy-v2', [
                'action' => 'adopt', '--target' => $target, '--backup' => $backup, '--offline' => true,
            ]) !== 0) {
            throw new RuntimeException('Cannot adopt synthetic writer fixture.');
        }

        return new self($directory, $digest);
    }

    /** @return array{PDO, array} Fresh connection and matching admission for one operation. */
    public function open(): array
    {
        $root = dirname(__DIR__, 3);
        $path = $this->directory.'/target.sqlite';
        $files = new OfflineFiles([$root, $root.'/framework/public']);
        $configuration = $files->readWriteConfiguration($path, $files->snapshot($path));

        return [(new SQLiteConnector)->connect($configuration), $configuration];
    }

    public function hasSidecars(): bool
    {
        foreach (['-journal', '-wal', '-shm'] as $suffix) {
            if (file_exists($this->directory.'/target.sqlite'.$suffix)) {
                return true;
            }
        }

        return false;
    }

    public function backupsUnchanged(): bool
    {
        return hash_file('sha256', $this->directory.'/original.sqlite') === $this->digest
            && hash_file('sha256', $this->directory.'/backup.sqlite') === $this->digest;
    }
}
