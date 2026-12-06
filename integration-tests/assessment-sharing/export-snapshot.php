<?php
declare(strict_types=1);

/** CLI fixture for a freshly initialized loopback-only MariaDB instance with no production connections. */
use CodingPanda\OjPlatform\Kernel\WordPress\AssessmentSharing;

if (PHP_SAPI !== 'cli' || !preg_match('/^[1-9][0-9]{0,4}$/D', getenv('OJ_SNAPSHOT_TEST_PORT') ?: '')
    || !getenv('OJ_SNAPSHOT_TEST_SECRET') || !in_array($argv[1] ?? '', ['oj-integration-rebuild/oj-platform','oj-platform-judge0'], true)) {
    throw new RuntimeException('Run against an isolated MariaDB with a generated test password and select the platform edition.');
}
require dirname(__DIR__,2).'/'.$argv[1].'/src/Kernel/WordPress/AssessmentSharing.php';

$dsn = 'mysql:host=127.0.0.1;port='.getenv('OJ_SNAPSHOT_TEST_PORT').';charset=utf8mb4';
$connect = static fn():PDO => new PDO($dsn,'root',getenv('OJ_SNAPSHOT_TEST_SECRET'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$reader = $connect();
$writer = $connect();
$name = 'oj_export_snapshot_'.bin2hex(random_bytes(8));
$reader->exec("CREATE DATABASE `$name`");
try {
    foreach ([$reader, $writer] as $connection) $connection->exec("USE `$name`");
    $writer->exec('CREATE TABLE materials(id INT PRIMARY KEY, revision INT NOT NULL) ENGINE=InnoDB');
    $writer->exec('CREATE TABLE questions(id INT PRIMARY KEY, revision INT NOT NULL) ENGINE=InnoDB');
    $writer->exec('INSERT INTO materials VALUES(21,1)');
    $writer->exec('INSERT INTO questions VALUES(21,1)');
    $reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $wpdb = new class($reader) {
        public function __construct(private PDO $connection) {}
        public function query(string $sql):int|false { return $this->connection->exec($sql); }
    };
    $writerId = (int)$writer->query('SELECT CONNECTION_ID()')->fetchColumn();
    $readerId = (int)$reader->query('SELECT CONNECTION_ID()')->fetchColumn();
    if ($readerId === $writerId) throw new RuntimeException('Two physical SQL connections are required.');

    $next = 2;
    $download = static function(int $actor, string $ref) use($reader, $writer, &$next):array {
        if ($actor !== 6 || $ref !== '21') throw new RuntimeException('Unexpected source');
        $material = (int)$reader->query('SELECT revision FROM materials WHERE id=21')->fetchColumn();
        if ($next !== null) {
            $writer->beginTransaction();
            foreach (['materials','questions'] as $table) {
                $writer->prepare("UPDATE $table SET revision=? WHERE id=21")->execute([$next]);
            }
            $writer->commit();
            $next = null;
        }
        $question = (int)$reader->query('SELECT revision FROM questions WHERE id=21')->fetchColumn();
        return [$material, $question];
    };
    $export = new ReflectionMethod(AssessmentSharing::class, 'exportSnapshot');
    $first = $export->invoke(null,$download,6,'21');
    $second = $export->invoke(null,$download,6,'21');
    $next = 3;
    $withoutSnapshot = $download(6,'21');
    if ($first !== [1,1] || $second !== [2,2] || $withoutSnapshot !== [2,3]) {
        throw new RuntimeException('Unexpected revisions '.json_encode([$first,$second,$withoutSnapshot]));
    }
    echo json_encode(['edition'=>$argv[1], 'engine'=>$reader->query('SELECT VERSION()')->fetchColumn(),
        'connections'=>[$readerId,$writerId], 'duringCommit'=>$first, 'nextDownload'=>$second, 'control'=>$withoutSnapshot], JSON_THROW_ON_ERROR)."\n";
} finally {
    $reader->exec("DROP DATABASE `$name`");
}
