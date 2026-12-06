<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Shared\Assessment;

use Closure;
use RuntimeException;

/** The importer installs its write-ahead recorder only while restoring an assessment. */
final class ImportWrites
{
    private static ?Closure $record = null;
    private static array $recovery = [];
    private static array $problemMarkers = [];

    public static function begin(Closure $record): void
    {
        if (self::$record !== null) { throw new RuntimeException('Nested assessment import.'); }
        self::$record = $record;
    }

    public static function finish(): void
    {
        self::$record = null;
        self::$problemMarkers = [];
    }

    public static function active(): bool { return self::$record !== null; }

    public static function registerJudge(string $kind, Closure $handler): void
    {
        self::$recovery[$kind] = $handler;
    }

    public static function judgeTitle(string $kind, string $title, int $id, string $backend): string
    {
        if (!self::active()) { return $title; }
        if (!isset(self::$recovery[$kind])) { throw new RuntimeException('Assessment recovery handler unavailable.'); }
        $marker = 'ojshare-'.bin2hex(random_bytes(16));
        $entry = ['type'=>$kind, 'title'=>$title, 'marker'=>$marker, 'id'=>$id, 'backend'=>$backend];
        (self::$record)($entry);
        if ($kind === 'problem') { self::$problemMarkers[$id] = $entry; }
        return $marker;
    }

    public static function file(string $path, string $sha256, bool $temporary = false, ?int $problemId = null): void
    {
        if (!self::active()) { return; }
        clearstatcache(true, $path);
        $parent = realpath(dirname($path));
        $name = basename($path);
        if ($parent === false || $name === '' || $name === '.' || $name === '..' || is_link($path) || file_exists($path)
            || !preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
            throw new RuntimeException('The assessment import requires a new file in an existing directory.');
        }
        $guard = $problemId === null ? null : (self::$problemMarkers[$problemId] ?? null);
        if ($problemId !== null && $guard === null) { throw new RuntimeException('Missing imported problem identity.'); }
        (self::$record)(['type'=>'file', 'directory'=>$parent, 'name'=>$name, 'sha256'=>$sha256,
            'temporary'=>$temporary, 'problem'=>$guard]);
    }

    public static function reconcile(array $entry, bool $committed): void
    {
        if ($entry['type'] !== 'file') {
            $handler = self::$recovery[$entry['type']] ?? null;
            if (!$handler) { throw new RuntimeException('Assessment recovery handler unavailable.'); }
            $handler($entry, $committed, null);
            return;
        }
        if ($committed && !$entry['temporary']) { return; }
        $cleanup = static function () use ($entry): void {
            $directory = $entry['directory'];
            if (!is_dir($directory)) { return; }
            if (realpath($directory) !== $directory || basename($entry['name']) !== $entry['name']) {
                throw new RuntimeException('The import file location changed.');
            }
            $path = $directory.DIRECTORY_SEPARATOR.$entry['name'];
            clearstatcache(true, $path);
            if (!file_exists($path) && !is_link($path)) { return; }
            if (is_link($path) || !is_file($path) ||
                (!$entry['temporary'] && hash_file('sha256',$path) !== $entry['sha256'])) {
                throw new RuntimeException('The import file was changed externally.');
            }
            if (!unlink($path)) { throw new RuntimeException('Could not remove the import file.'); }
        };
        if ($entry['problem'] !== null && !$committed) {
            $handler = self::$recovery['problem'] ?? null;
            if (!$handler) { throw new RuntimeException('Problem recovery handler unavailable.'); }
            $handler($entry['problem'], false, $cleanup);
        } else {
            $cleanup();
        }
    }
}
