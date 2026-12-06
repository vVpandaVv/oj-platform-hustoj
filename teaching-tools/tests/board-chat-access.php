<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Database/Installer.php';
require dirname(__DIR__).'/src/Sessions/Tool_Session_Repository.php';
function current_time(string $format,bool $gmt): string {return '2026-11-22 00:00:00';}
$wpdb=new class {
    public string $prefix='test_'; public PDO $db;
    public function __construct(){ $this->db=new PDO('sqlite::memory:'); }
    public function prepare($sql,...$values){return vsprintf($sql,array_map(fn($v)=>is_int($v)?$v:$this->db->quote($v),$values));}
    public function get_var($sql){return $this->db->query($sql)->fetchColumn();}
};
$wpdb->db->exec("CREATE TABLE test_teaching_tools_sessions(id INTEGER,owner_user_id INTEGER,tool_type TEXT,status TEXT,expires_at TEXT);
CREATE TABLE test_teaching_tools_session_participants(session_id INTEGER,user_id INTEGER,accepted_at TEXT);
CREATE TABLE test_teaching_tools_session_hosts(session_id INTEGER,user_id INTEGER,role TEXT);
INSERT INTO test_teaching_tools_sessions VALUES(1,1,'whiteboard','active','2099-01-01');
INSERT INTO test_teaching_tools_session_participants VALUES(1,2,NULL)");
$read=static fn(int $actor):bool=>\TeachingTools\Sessions\Tool_Session_Repository::can_read_chat_board(1,$actor);
if ($read(2)) {throw new RuntimeException('Invitation is not chat access');}
$wpdb->db->exec("UPDATE test_teaching_tools_session_participants SET accepted_at='2026-11-28'");
if (!$read(2) || $read(3) || !$read(1)) {throw new RuntimeException('Membership check failed');}
$wpdb->db->exec('DELETE FROM test_teaching_tools_session_participants');
if ($read(2)) {throw new RuntimeException('Removed participant');}
$wpdb->db->exec("UPDATE test_teaching_tools_sessions SET expires_at='2000-01-01'");
if ($read(1)) {throw new RuntimeException('Expired board');}
echo "Board chat: participant, nonmember, owner, revocation and expiry checks passed.\n";
