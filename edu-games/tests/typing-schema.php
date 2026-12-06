<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
define('ABSPATH',__DIR__.'/fixtures/wp/');
function dbDelta($sql): void {$GLOBALS['typing_schemas'][]=$sql;}
$wpdb=new class {
    public string $prefix='wp_',$missing='';
    public function get_charset_collate(): string {return 'DEFAULT CHARACTER SET utf8mb4';}
    public function esc_like($value): string {return $value;}
    public function prepare($sql,$value): string {return str_replace('%s',"'".$value."'",$sql);}
    public function get_var($sql): ?string {preg_match("/'([^']+)'/",$sql,$m);return ($m[1]??'')===$this->missing?null:($m[1]??null);}
};
if(!EduGames\Typing\Repository::install())throw new RuntimeException('Schema must install');
$schemas=$GLOBALS['typing_schemas'];
if(count($schemas)!==6)throw new RuntimeException('Expected three original and three additive tables');
foreach(['seeds','batches','reviews'] as $table){$sql=implode("\n",array_filter($schemas,static fn($s)=>str_contains($s,'CREATE TABLE wp_edu_games_typing_'.$table.' (')));if(!str_contains($sql,'ENGINE=InnoDB'))throw new RuntimeException('New tables must be transactional');}
$sql=$schemas[4];
foreach(['PRIMARY KEY  (run_id,revision)','UNIQUE KEY request_once (run_id,request_id)','request_id varbinary(64)','received_at decimal(20,6)'] as $required)if(!str_contains($sql,$required))throw new RuntimeException('Missing ordered/idempotent batch schema: '.$required);
if(preg_match('/\b(DROP|DELETE|TRUNCATE|RENAME)\b/',implode("\n",$schemas)))throw new RuntimeException('Migration must not remove existing data');
$review=$schemas[5];foreach(['PRIMARY KEY  (evaluation_id,user_id)','score_json text NULL','feedback_approved tinyint(1)','published tinyint(1)'] as $required)if(!str_contains($review,$required))throw new RuntimeException('Missing D-016 review schema: '.$required);
foreach(['note_basis text NULL','note text NULL','note_approved tinyint(1)','note_recheck tinyint(1)','published_json text NULL'] as $required)if(!str_contains($review,$required))throw new RuntimeException('Missing D-017 review schema: '.$required);
$wpdb->missing='wp_edu_games_typing_reviews';if(EduGames\Typing\Repository::install())throw new RuntimeException('A missing review table must fail the schema readiness check');
$wpdb->missing='wp_edu_games_typing_batches';if(EduGames\Typing\Repository::install())throw new RuntimeException('A missing additive table must fail the schema readiness check');
echo "Typing schema: additive tables, transactional engine, case-sensitive idempotency and failure detection passed\n";
