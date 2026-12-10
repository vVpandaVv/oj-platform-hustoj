<?php
declare(strict_types=1);
namespace CodingPanda\OjResearch\Infrastructure;

use CodingPanda\OjResearch\Contract\StudyArchiveStore;
use DomainException;
use RuntimeException;

/** Non-autoloaded option metadata leaves native study and analysis snapshots byte-identical. */
final class WordPressStudyArchiveStore implements StudyArchiveStore
{
    public const PREFIX='oj_research_student_archive_';
    public function __construct(private readonly object $db) {}
    private function raw(int $id): ?string
    {
        if($id<1)throw new DomainException('연구 번호를 확인하세요.',400);
        $raw=$this->db->get_var($this->db->prepare("SELECT option_value FROM {$this->db->options} WHERE option_name=%s",self::PREFIX.$id));
        if($this->db->last_error!=='')throw new RuntimeException('Research visibility unavailable.');
        if($raw!==null&&!is_string($raw))throw new RuntimeException('Research visibility metadata invalid.');
        return $raw;
    }
    private function decode(?string $raw): array
    {
        if($raw===null)return ['revision'=>0,'archived'=>false];
        $state=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($state)||!is_int($state['revision']??null)||$state['revision']<1||!is_bool($state['archived']??null))throw new RuntimeException('Research visibility metadata invalid.');
        return $state;
    }
    public function read(int $study): array {return array_intersect_key($this->decode($this->raw($study)),array_flip(['revision','archived']));}
    public function change(int $actor,int $study,int $revision,bool $archived,string $command): array
    {
        if($actor<1||$revision<0||!preg_match('/^[A-Za-z0-9_-]{16,80}$/D',$command))throw new DomainException('연구 보관 요청을 확인하세요.',400);
        $raw=$this->raw($study);$old=$this->decode($raw);$digest=hash('sha256',json_encode([$actor,$study,$revision,$archived],JSON_THROW_ON_ERROR));
        if(($old['commandId']??null)===$command){
            if(!hash_equals($old['digest']??'',$digest))throw new DomainException('같은 요청 번호의 내용이 다릅니다.',409);
            return ['revision'=>$old['revision'],'archived'=>$old['archived']];
        }
        if($old['revision']!==$revision)throw new DomainException('연구 보관 상태가 변경되었습니다. 다시 불러오세요.',409);
        $next=['revision'=>$revision+1,'archived'=>$archived,'actor'=>$actor,'commandId'=>$command,'digest'=>$digest,'changedAt'=>gmdate('c')];
        $value=json_encode($next,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$key=self::PREFIX.$study;
        $sql=$raw===null?$this->db->prepare("INSERT IGNORE INTO {$this->db->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')",$key,$value)
            :$this->db->prepare("UPDATE {$this->db->options} SET option_value=%s WHERE option_name=%s AND option_value=%s",$value,$key,$raw);
        $written=$this->db->query($sql);
        if($written===false)throw new RuntimeException('Research visibility save failed.');
        if($written!==1)throw new DomainException('다른 보관 요청과 충돌했습니다. 다시 불러오세요.',409);
        if(function_exists('wp_cache_delete'))wp_cache_delete($key,'options');
        return ['revision'=>$next['revision'],'archived'=>$archived];
    }
}
