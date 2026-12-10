<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\AiDashboardBackupBinding as Binding;
use OJAI\Dashboard\Database\Foundation\Schema_Catalog;

// Run with php -d extension=mysqli. Mock only the two DB result sets, never a real site or wp-config.
$platform = dirname(__DIR__, 2);
define('ABSPATH', __DIR__ . '/');
define('DB_HOST', 'localhost:3307');
define('DB_NAME', 'school');
function is_multisite(): bool { return $GLOBALS['network']; }
$GLOBALS['network'] = false;
foreach (['Schema_Profile', 'Table_Definition', 'Schema_Catalog'] as $class) {
    require dirname($platform, 2) . "/oj-ai-dashboard/src/Database/Foundation/$class.php";
}
require "$platform/modules/Migration/Infrastructure/WordPress/AiDashboardBackupBinding.php";

final class BindingResult extends mysqli_result
{
    public function __construct(private array $fixture) {}
    public function fetch_all(int $mode = MYSQLI_NUM): array { return $this->fixture; }
    public function fetch_row(): ?array { return $this->fixture[0] ?? null; }
}

$db = new class extends mysqli {
    public array $queries = [];
    public array $ledger = [];
    public array $seed = [];
    public function __construct() {}
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        $this->queries[] = $query;
        if (str_starts_with($query, 'SELECT DATABASE()') && str_contains($query, "FROM oj_ai_installations WHERE addon_id = 'oj-ai-dashboard' LIMIT 2")) {
            return new BindingResult($this->ledger);
        }
        if (str_starts_with($query, 'SELECT public_id FROM oj_ai_audit_events')
            && str_contains($query, "action_key = 'assessment_configuration.seeded' AND object_type = 'assessment_configuration'")
            && str_contains($query, 'ORDER BY id ASC LIMIT 1')) {
            return new BindingResult($this->seed);
        }
        throw new LogicException('Unexpected query');
    }
};
$wpdb = (object)['dbh' => $db, 'prefix' => 'school_'];
$install = str_repeat('a', 32);
$catalog = new Schema_Catalog();
$original = [
    'db_name' => DB_NAME, 'id' => '1', 'created_at_utc' => '2025-01-01 09:00:00',
    'addon_id' => $catalog::ADDON_ID, 'owner_marker' => $catalog->owner_marker(),
    'schema_version' => $catalog::SCHEMA_VERSION, 'schema_fingerprint' => $catalog->fingerprint(), 'state' => 'runtime_ready',
];
$db->ledger = [$original];
$db->seed = [[str_repeat('A', 26)]];
$check = static function (bool $ok, string $why): void { if (!$ok) { throw new RuntimeException($why); } };
$denied = static function (callable $action, string $why): void {
    try { $action(); } catch (DomainException) { return; }
    throw new RuntimeException($why);
};
$preview = static fn () => Binding::assertBound($db, $install, $wpdb->prefix);
$apply = static fn () => Binding::assertBound($db, $install, $wpdb->prefix, true);
$denied($preview, 'Missing approval must block');
$check(!$db->queries, 'Missing pin must not probe tables');
$pin = Binding::pinForReview($db, $install, $wpdb->prefix);
$check(!defined('OJ_AI_DASHBOARD_BACKUP_PIN'), 'Pin review must not grant approval');
$denied($preview, 'Generating a candidate must not approve it');
$approval = ['binding'=>$pin,'installation'=>$install,'sitePrefix'=>$wpdb->prefix,'actor'=>42,'approvedAt'=>'2026-12-07T00:00:00Z'];
$check(Binding::assertBound($db,$install,$wpdb->prefix,false,$approval)===$pin,'Explicit platform approval works without a wp-config pin');
$check(Binding::assertBound($db,$install,$wpdb->prefix,true,$approval)===$pin,'Platform approval is rechecked inside restore apply');
foreach (['installation'=>str_repeat('b',32),'sitePrefix'=>'foreign_','actor'=>0,'approvedAt'=>'yesterday','binding'=>'v1:'.str_repeat('c',64)] as $key=>$value) {
    $denied(static fn()=>Binding::assertBound($db,$install,$wpdb->prefix,false,array_replace($approval,[$key=>$value])), 'Invalid/copied platform approval: '.$key);
}
$db->seed = [[str_repeat('B',26)]];
$denied(static fn()=>Binding::assertBound($db,$install,$wpdb->prefix,true,$approval),'Copied AI tables cannot reuse a UI approval');
$db->seed = [[str_repeat('A',26)]];
define('OJ_AI_DASHBOARD_BACKUP_PIN', $pin);
$db->queries = [];
$check($preview() === $pin && $apply() === $pin, 'Return the approved identity for the archive and restore plan');
$check(count($db->queries) === 4, 'Each operation must read both live anchors');
foreach ($db->queries as $i => $sql) {
    $check(str_ends_with($sql, ' FOR UPDATE') === ($i >= 2), 'Apply must lock both anchors');
}
$db->seed = [[str_repeat('B', 26)]];
$denied($apply, 'Valid schema copied from another installation after preview must fail apply');
$db->seed = [];
$denied($preview, 'Deleted seed audit record must block');
$db->seed = [[str_repeat('A', 26)]];
$denied(static fn () => Binding::assertBound($db, str_repeat('b', 32), $wpdb->prefix), 'Wrong OJ installation ID');
$wpdb->prefix = 'foreign_';
$denied($preview, 'Wrong WP prefix');
$wpdb->prefix = 'school_';
foreach (['state' => 'installing', 'db_name' => 'other', 'created_at_utc' => '2026-01-01 09:00:00',
    'owner_marker' => str_repeat('0', 64), 'schema_version' => '0', 'schema_fingerprint' => str_repeat('0', 64)] as $key => $wrong) {
    $db->ledger = [array_replace($original, [$key => $wrong])];
    $denied($preview, "Wrong ledger field: $key");
}
foreach ([[], [$original, $original]] as $invalid) {
    $db->ledger = $invalid;
    $denied($preview, 'Expected exactly one ledger row');
}
$db->ledger = [$original];
$GLOBALS['network'] = true;
$denied($apply, 'Multisite cannot use a site-local pin');
echo "Dashboard backup binding OK: explicit pin, stale/foreign rejection and preview/apply recheck.\n";
