<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use Closure;
use DomainException;
use Throwable;

/** Resolve authorized DB references with fixed storage getters; never walk an upload directory. */
final class ScopedBackupFiles
{
    private const KINDS=['learning-materials-private','ml-private-artifact','teaching-whiteboard-session','wordpress-media-references'];
    private int $count=0;
    private int $bytes=0;
    private array $seen=[];
    private array $resolvers;

    /** Optional trusted test/host adapters are dependency injection, never request or archive values. */
    public function __construct(private readonly ?Closure $readRows=null,array $resolvers=[])
    {
        if (array_diff(array_keys($resolvers),['material','ml','whiteboard','media'])) { throw new DomainException('첨부파일 저장소 연결을 확인하세요.'); }
        foreach ($resolvers as $resolver) { if (!$resolver instanceof Closure) { throw new DomainException('첨부파일 저장소 연결을 확인하세요.'); } }
        $this->resolvers=$resolvers;
    }

    /** @return iterable<array{name:string,kind:string,path:string,root:string}> */
    public function collect(array $plan,ScopedBackupDatabase $db,array $columns): iterable
    {
        $this->count=0; $this->bytes=0; $this->seen=[];
        $descriptors=$plan['files']??[];
        if (($descriptors['kind']??null)==='wordpress_attachments') {
            if (($descriptors['schema']??null)!=='oj_platform.wordpress_attachment_files.v1') { throw new DomainException('WordPress 첨부파일 백업 계약을 확인하세요.'); }
            $ids=$descriptors['attachment_ids']??[];
            if (!is_array($ids) || !array_is_list($ids) || count($ids)>10000) { throw new DomainException('검증된 미디어 원본 목록을 확인하세요.'); }
            foreach ($ids as $id) { foreach ($this->media($this->id($id),true,[]) as $source) { if ($out=$this->source($source)) { yield $out; } } }
            return;
        }
        if (!is_array($descriptors) || !array_is_list($descriptors) || count($descriptors)>32) { throw new DomainException('첨부파일 백업 연결을 확인하세요.'); }
        foreach ($descriptors as $descriptor) {
            $scope=$this->descriptor($descriptor,$plan,$columns); $kind=$descriptor['path_kind'];
            $id=$descriptor['id_column']; $column=$descriptor['path_column'];
            $select=[$id,$column];
            foreach ([$descriptor['hash_column']??null,$descriptor['size_column']??null,'post_author','post_id'] as $field) {
                if (is_string($field) && in_array($field,$columns[$scope['table']],true)) { $select[]=$field; }
            }
            $select=array_values(array_unique($select));
            $names=implode(',',array_map(ScopedBackupDatabase::identifier(...),$select));
            // All getters run after this unbuffered cursor closes. Only bounded file references,
            // not whole lesson/whiteboard documents, remain in memory between the two phases.
            $references=[];
            foreach ($this->rows($db,'SELECT '.$names.' FROM '.ScopedBackupDatabase::identifier($scope['table']).' WHERE '.$scope['where'],$scope['params']??[]) as $row) {
                $rowId=$this->id($row[$id]??null); $value=$row[$column]??null;
                if ($value===null || $value==='') { continue; }
                if (!is_string($value) || strlen($value)>16777216) { throw new DomainException('첨부파일 참조가 처리 한도를 넘습니다.'); }
                if ($kind==='learning-materials-private' || $kind==='ml-private-artifact') {
                    $references[]=['id'=>$rowId,'value'=>$value,'hash'=>isset($descriptor['hash_column'])?$row[$descriptor['hash_column']]??null:null,
                        'bytes'=>isset($descriptor['size_column'])?$row[$descriptor['size_column']]??null:null];
                } elseif ($kind==='teaching-whiteboard-session') {
                    foreach ($this->whiteboardReferences($value) as $file) { $references[$rowId.':'.$file]=['id'=>$rowId,'value'=>$file]; }
                } else {
                    $origin=isset($row['post_id'])?$this->id($row['post_id']):$rowId;
                    $author=isset($row['post_author']) && (string)$row['post_author']!=='0'?$this->id($row['post_author']):null;
                    foreach ($this->mediaReferences($value) as $reference) {
                        $key=hash('sha256',$reference['type'].':'.$reference['value']);
                        if (!isset($references[$key])) { $references[$key]=$reference+['origins'=>[]]; }
                        $references[$key]['origins'][$origin]=$author;
                    }
                }
                if (count($references)>10000) { throw new DomainException('첨부파일 참조 수가 한도를 넘습니다. 범위를 나누어 백업하세요.'); }
            }
            foreach ($references as $reference) {
                try {
                if ($kind==='learning-materials-private') { $files=[$this->material($reference)]; }
                elseif ($kind==='ml-private-artifact') { $files=[$this->ml($reference)]; }
                elseif ($kind==='teaching-whiteboard-session') { $files=[$this->whiteboard($reference)]; }
                else {
                    $mediaId=$reference['type']==='id'?$this->id($reference['value']):$this->mediaId($reference['value']);
                    // An external, non-WordPress URL is preserved as a link, never fetched over HTTP.
                    if ($mediaId===null) { continue; }
                    $files=$this->media($mediaId,($plan['metadata']['mode']??null)==='global',$reference['origins']);
                }
                foreach ($files as $file) { if ($source=$this->source($file)) { yield $source; } }
                } catch (DomainException $error) { throw $error; }
                catch (Throwable $error) { throw new DomainException('필수 첨부파일 원본이 없거나 저장소 연결을 확인하지 못했습니다.',0,$error); }
            }
        }
    }

    private function descriptor(mixed $d,array $plan,array $columns): array
    {
        if (!is_array($d) || !in_array($d['path_kind']??null,self::KINDS,true) || !is_string($d['addon']??null) || !is_string($d['part']??null)) { throw new DomainException('등록된 첨부파일 종류만 백업할 수 있습니다.'); }
        $scope=$plan['tables'][$d['addon'].':'.$d['part']]??null;
        if (!is_array($scope) || ($d['table']??null)!==$scope['table'] || ($d['where']??null)!==$scope['where'] || ($d['params']??[])!==($scope['params']??[])
            || !isset($columns[$scope['table']]) || !is_array($columns[$scope['table']])) { throw new DomainException('첨부파일과 평가 자료의 권한 범위가 다릅니다.'); }
        foreach (['id_column','path_column','hash_column','size_column'] as $key) {
            if (!isset($d[$key])) { if (in_array($key,['id_column','path_column'],true)) { throw new DomainException('필수 첨부파일 참조 열을 확인하세요.'); } continue; }
            if (!is_string($d[$key]) || !in_array($d[$key],$columns[$scope['table']],true)) { throw new DomainException('첨부파일 참조 열을 확인하세요.'); }
            ScopedBackupDatabase::identifier($d[$key]);
        }
        return $scope;
    }
    private function rows(ScopedBackupDatabase $db,string $sql,array $params): iterable
    { return $this->readRows?($this->readRows)($sql,$params):$db->iterate($sql,$params); }

    private function material(array $r): array
    {
        $key=$r['value'];
        if (!preg_match('/^[a-f0-9]{48}\.(?:pdf|pptx?|docx?|xlsx?|txt|csv|jpe?g|png|gif|webp)$/D',$key)) { throw new DomainException('보호 학습자료의 저장 파일명을 확인하세요.'); }
        if (isset($this->resolvers['material'])) { $file=($this->resolvers['material'])($key,$r); }
        else {
            $class='LearningMaterials\\Materials\\Material_Storage'; $this->load($class,'learning-materials/src/Materials/Material_Storage.php');
            $store=new $class(); $stream=$store->open($key);
            if (!is_resource($stream)) { throw new DomainException('보호 학습자료 원본을 열지 못했습니다.'); }
            fclose($stream);
            if (!defined('WP_CONTENT_DIR')) { throw new DomainException('학습자료 비공개 루트를 확인하세요.'); }
            $root=rtrim(WP_CONTENT_DIR,'/\\').DIRECTORY_SEPARATOR.'learning-materials-private';
            $file=['path'=>$root.DIRECTORY_SEPARATOR.$key,'root'=>$root];
        }
        return $file+['name'=>'attachments/learning-materials/'.$r['id'].'/'.$key,'bytes'=>$r['bytes'],'hash'=>$r['hash']];
    }
    private function ml(array $r): array
    {
        $key=$r['value'];
        if (!preg_match('#^artifacts/[0-9]{4}/(?:0[1-9]|1[0-2])/[a-f0-9]{32}\.mlpx$#D',$key)) { throw new DomainException('ML 제출물의 상대 저장 키를 확인하세요.'); }
        if (isset($this->resolvers['ml'])) { $file=($this->resolvers['ml'])($key,$r); }
        else {
            $class='OJML\\Playgrounds\\Storage\\PrivateArtifactStore'; $this->load($class,'oj-ml-playgrounds/src/Storage/PrivateArtifactStore.php');
            $store=new $class(); $file=['path'=>$store->pathFor($key),'root'=>$store->root()];
        }
        if (!is_string($r['hash']) || !preg_match('/^[a-f0-9]{64}$/D',$r['hash']) || $r['bytes']===null) { throw new DomainException('ML 제출물의 원본 지문·크기를 확인하세요.'); }
        return $file+['name'=>'attachments/oj-ml-playgrounds/'.$r['id'].'.mlpx','hash'=>$r['hash'],'bytes'=>$r['bytes']];
    }
    private function whiteboard(array $r): array
    {
        $name=$r['value'];
        if (!preg_match('/^(?:bg-)?[a-z0-9]{32}\.(?:png|jpg|webp)$/D',$name)) { throw new DomainException('칠판 이미지 파일명을 확인하세요.'); }
        if (isset($this->resolvers['whiteboard'])) { $file=($this->resolvers['whiteboard'])($r['id'],$name); }
        else {
            $class='TeachingTools\\Addon\\Whiteboard\\Whiteboard_Image_Repository'; $this->load($class,'teaching-tools/src/Addon/Whiteboard/Whiteboard_Image_Repository.php');
            $uploads=$this->uploads(); $root=$uploads['basedir'].DIRECTORY_SEPARATOR.'teaching-tools-whiteboard'.DIRECTORY_SEPARATOR.$r['id'];
            $found=$class::find($r['id'],$name);
            if (!is_array($found) || !is_string($found['path']??null)) { throw new DomainException('칠판 이미지가 없거나 암호화 원본을 검증하지 못했습니다.'); }
            // Preserve the authenticated sealed .bin bytes, not a temporary decrypted public image.
            $file=['path'=>$found['path'],'root'=>$root]; unset($found);
        }
        return $file+['name'=>'attachments/teaching-tools/'.$r['id'].'/'.$name.(str_starts_with($name,'bg-')?'.bin':'')];
    }
    private function whiteboardReferences(string $text): array
    {
        $values=$this->structuredReferences($text,false); $out=[];
        foreach ($values as $v) {
            if (preg_match('/^(?:bg-)?[a-z0-9]{32}\.(?:png|jpg|webp)$/D',$v)) { $out[$v]=$v; continue; }
            $query=parse_url(html_entity_decode($v,ENT_QUOTES|ENT_HTML5,'UTF-8'),PHP_URL_QUERY);
            if (!is_string($query)) { continue; } parse_str($query,$params);
            if (($params['action']??null)==='teaching_tools_whiteboard_image') {
                if (!is_string($params['file']??null) || !preg_match('/^(?:bg-)?[a-z0-9]{32}\.(?:png|jpg|webp)$/D',$params['file'])) { throw new DomainException('칠판에 연결된 이미지 파일명을 확인하세요.'); }
                $out[$params['file']]=$params['file'];
            }
        }
        return array_values($out);
    }
    private function mediaReferences(string $text): array
    {
        $out=[];
        foreach ($this->structuredReferences($text,true) as $value) {
            if (is_int($value)) { $out[]=['type'=>'id','value'=>$value]; }
            elseif (is_string($value) && $value!=='') { $out[]=['type'=>'url','value'=>html_entity_decode($value,ENT_QUOTES|ENT_HTML5,'UTF-8')]; }
        }
        return $out;
    }
    private function structuredReferences(string $text,bool $media): array
    {
        $text=trim($text); $refs=[];
        $serialized=$media && preg_match('/^a:[0-9]+:/D',$text);
        if ($serialized) {
            if (substr_count($text,';')+substr_count($text,'{')>100000) { throw new DomainException('직렬화된 첨부 참조 구조가 너무 큽니다.'); }
            $value=@unserialize($text,['allowed_classes'=>false,'max_depth'=>64]);
            if (!is_array($value)) { throw new DomainException('직렬화된 읽기자료 첨부 참조를 확인하세요.'); }
        } elseif ($text==='' || $text[0]!=='{' && $text[0]!=='[') {
            if (!$media) { throw new DomainException('칠판 첨부 참조의 JSON 구조를 확인하세요.'); }
            $offset=0;
            while (preg_match('/(?:src|href|poster)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i',$text,$m,PREG_OFFSET_CAPTURE,$offset)) {
                $offset=$m[0][1]+strlen($m[0][0]); $refs[]=($m[1][0]??'')!==''?$m[1][0]:(($m[2][0]??'')!==''?$m[2][0]:($m[3][0]??''));
                if (count($refs)>10000) { throw new DomainException('첨부 참조 수가 너무 많습니다.'); }
            }
            return $refs;
        }
        if (!$serialized) {
        $quoted=false; $escaped=false; $tokens=0;
        for ($i=0,$length=strlen($text);$i<$length;++$i) {
            $c=$text[$i];
            if ($quoted) { if ($escaped) { $escaped=false; } elseif ($c==='\\') { $escaped=true; } elseif ($c==='"') { $quoted=false; } continue; }
            if ($c==='"') { $quoted=true; }
            if (($c===',' || $c===':' || $c==='[' || $c==='{') && ++$tokens>100000) { throw new DomainException('첨부 참조 JSON의 항목 수가 너무 많습니다.'); }
        }
        try { $value=json_decode($text,true,64,JSON_THROW_ON_ERROR); }
        catch (Throwable $error) { throw new DomainException('첨부 참조의 JSON 구조를 확인하세요.',0,$error); }
        }
        $count=0;
        $walk=function (mixed $v,int $depth=0) use (&$walk,&$refs,&$count,$media): void {
            if (++$count>100000 || $depth>64 || is_object($v)) { throw new DomainException('첨부 참조 구조가 너무 크거나 허용하지 않은 객체가 있습니다.'); }
            if (!is_array($v)) { return; }
            foreach ($v as $key=>$child) {
                if (is_array($child) || is_object($child)) { $walk($child,$depth+1); }
                elseif ($media && in_array($key,['attachmentId','attachment_id','mediaId','media_id'],true) && (is_int($child) || is_string($child) && ctype_digit($child))) { $refs[]=$this->id($child); }
                elseif (is_string($child) && ($media?in_array($key,['src','url','href','poster','thumbnail'],true)
                    :in_array($key,['file','filename','src','url','imageUrl','backgroundUrl'],true) || str_contains($child,'action=teaching_tools_whiteboard_image'))) { $refs[]=$child; }
                if (count($refs)>10000) { throw new DomainException('첨부 참조 수가 너무 많습니다.'); }
            }
        };
        $walk($value); return $refs;
    }

    private function mediaId(string $url): ?int
    {
        $uploads=$this->uploads(); $base=$uploads['baseurl'];
        $decoded=rawurldecode($url); $urlPath=parse_url($decoded,PHP_URL_PATH); $basePath=parse_url($base,PHP_URL_PATH)?:'/';
        $host=parse_url($decoded,PHP_URL_HOST); $baseHost=parse_url($base,PHP_URL_HOST);
        $local=($host===null || is_string($host) && is_string($baseHost) && strcasecmp($host,$baseHost)===0)
            && is_string($urlPath) && str_starts_with($urlPath,rtrim($basePath,'/').'/');
        if (!$local) { return null; }
        if (!function_exists('attachment_url_to_postid')) { throw new DomainException('WordPress 미디어 원본 조회 기능이 없습니다.'); }
        $canonical=(parse_url($base,PHP_URL_SCHEME)?:'https').'://'.$baseHost.(parse_url($base,PHP_URL_PORT)?':'.parse_url($base,PHP_URL_PORT):'').$urlPath;
        $id=attachment_url_to_postid($canonical);
        if (!$id && preg_match('/-[1-9][0-9]*x[1-9][0-9]*(\.[A-Za-z0-9]{1,8})$/D',$canonical)) {
            $original=preg_replace('/-[1-9][0-9]*x[1-9][0-9]*(\.[A-Za-z0-9]{1,8})$/D','$1',$canonical);
            $candidate=attachment_url_to_postid($original);
            if ($candidate && function_exists('wp_get_attachment_metadata')) {
                $metadata=wp_get_attachment_metadata($candidate);
                foreach (is_array($metadata)?($metadata['sizes']??[]):[] as $size) {
                    if (is_array($size) && ($size['file']??null)===basename($urlPath)) { $id=$candidate; break; }
                }
            }
        }
        if (!$id) { throw new DomainException('읽기자료의 로컬 미디어 주소에 연결된 원본을 찾지 못했습니다.'); }
        return $this->id($id);
    }
    private function media(int $id,bool $authorized,array $origins): iterable
    {
        if (isset($this->resolvers['media'])) { $files=($this->resolvers['media'])($id,$authorized,$origins); foreach ($files as $file) { yield $file; } return; }
        foreach (['get_attached_file','wp_get_attachment_metadata','get_post_field'] as $function) { if (!function_exists($function)) { throw new DomainException('WordPress 미디어 원본 조회 기능이 없습니다.'); } }
        if (get_post_field('post_type',$id)!=='attachment') { throw new DomainException('자료에 연결된 미디어 원본이 없습니다.'); }
        if (!$authorized) {
            $owner=(int)get_post_field('post_author',$id); $parent=(int)get_post_field('post_parent',$id); $allowed=false;
            foreach ($origins as $origin=>$author) {
                $author??=(int)get_post_field('post_author',(int)$origin);
                if ($owner>0 && $owner===(int)$author || $parent>0 && $parent===(int)$origin) { $allowed=true; break; }
            }
            if (!$allowed && (!function_exists('current_user_can') || !current_user_can('edit_post',$id))) { throw new DomainException('읽기자료에 연결된 미디어 원본의 소유 관계를 확인하지 못했습니다.'); }
        }
        $uploads=$this->uploads(); $root=$uploads['basedir']; $main=get_attached_file($id,true);
        if (!is_string($main) || $main==='') { throw new DomainException('미디어 원본 파일의 저장 위치를 확인하지 못했습니다.'); }
        $path=$this->inside($main,$root); $metadata=wp_get_attachment_metadata($id); $files=[basename($path)=>$path];
        if ($metadata!==false && !is_array($metadata)) { throw new DomainException('미디어 파생 파일 목록을 확인하지 못했습니다.'); }
        if (is_array($metadata)) {
            if (isset($metadata['sizes']) && (!is_array($metadata['sizes']) || count($metadata['sizes'])>512)) { throw new DomainException('미디어 파생 파일 목록을 확인하세요.'); }
            if (!empty($metadata['original_image'])) { $name=$this->basename($metadata['original_image']); $files[$name]=dirname($path).DIRECTORY_SEPARATOR.$name; }
            foreach ($metadata['sizes']??[] as $size) {
                if (!is_array($size) || !is_string($size['file']??null)) { throw new DomainException('미디어 파생 이미지 목록을 확인하세요.'); }
                $name=$this->basename($size['file']); $files[$name]=dirname($path).DIRECTORY_SEPARATOR.$name;
                if (count($files)>512) { throw new DomainException('미디어 파생 이미지 수가 너무 많습니다.'); }
            }
        }
        foreach ($files as $name=>$file) { yield ['name'=>'attachments/wordpress/'.$id.'/'.$name,'path'=>$file,'root'=>$root]; }
    }
    private function source(array $file): ?array
    {
        if (!is_string($file['name']??null) || !is_string($file['path']??null) || !is_string($file['root']??null)
            || !preg_match('#^attachments/[A-Za-z0-9_-]+/[A-Za-z0-9_./\x{0080}-\x{10ffff} -]+$#uD',$file['name'])
            || str_contains($file['name'],'..') || strlen($file['name'])>512) { throw new DomainException('첨부파일 백업 경로를 확인하세요.'); }
        $path=$this->inside($file['path'],$file['root']); $size=filesize($path);
        if (!is_int($size) || $size<0 || $size>2147483648) { throw new DomainException('첨부파일 크기를 확인하세요.'); }
        if (isset($file['bytes']) && (!is_numeric($file['bytes']) || (int)$file['bytes']!==$size)) { throw new DomainException('첨부파일 크기가 자료 원장과 다릅니다.'); }
        if (isset($file['hash']) && (!is_string($file['hash']) || !preg_match('/^[a-f0-9]{64}$/D',$file['hash'])
            || !hash_equals($file['hash'],hash_file('sha256',$path)))) { throw new DomainException('첨부파일의 지문이 자료 원장과 다릅니다.'); }
        if (isset($this->seen[$file['name']])) {
            if ($this->seen[$file['name']]!==$path) { throw new DomainException('같은 첨부파일 이름이 다른 원본을 가리킵니다.'); }
            return null;
        }
        if (++$this->count>10000 || $size>2147483648-$this->bytes) { throw new DomainException('첨부파일 수 또는 전체 크기가 백업 한도를 넘습니다.'); }
        $this->bytes+=$size; $this->seen[$file['name']]=$path;
        $out=['name'=>$file['name'],'kind'=>'attachment','path'=>$path,'root'=>(string)realpath($file['root']),'expectedBytes'=>$size];
        $out['expectedSha256']=isset($file['hash'])?$file['hash']:hash_file('sha256',$path);
        if (!is_string($out['expectedSha256'])) { throw new DomainException('첨부파일의 지문을 계산하지 못했습니다.'); }
        return $out;
    }
    private function inside(string $path,string $root): string
    {
        $base=realpath($root); $resolved=realpath($path);
        if (!$base || !$resolved || is_link($root) || is_link($path) || !is_file($resolved)) { throw new DomainException('첨부파일 원본이 없거나 연결된 파일입니다.'); }
        $normalize=static fn($v)=>PHP_OS_FAMILY==='Windows'?strtolower(str_replace('\\','/',$v)):str_replace('\\','/',$v);
        $base=rtrim($base,'/\\'); $lexical=str_replace('\\','/',$path); $prefix=rtrim(str_replace('\\','/',$root),'/').'/';
        if (!str_starts_with($normalize($resolved),$normalize($base).'/') || !str_starts_with($normalize($lexical),$normalize($prefix))) { throw new DomainException('첨부파일이 검증된 저장소 밖에 있습니다.'); }
        $current=rtrim($root,'/\\');
        foreach (explode('/',substr($lexical,strlen($prefix))) as $part) {
            if ($part==='' || $part==='.' || $part==='..' || str_contains($part,':')) { throw new DomainException('첨부파일 상대 경로를 확인하세요.'); }
            $current.=DIRECTORY_SEPARATOR.$part;
            if (is_link($current)) { throw new DomainException('첨부파일 경로에 연결된 폴더가 있습니다.'); }
        }
        $stat=lstat($resolved);
        if (!is_array($stat) || ($stat['mode']&0170000)!==0100000) { throw new DomainException('일반 첨부파일만 백업할 수 있습니다.'); }
        return $resolved;
    }
    private function basename(mixed $name): string
    {
        if (!is_string($name) || $name==='' || strlen($name)>255 || preg_match('/[\x00-\x1f\x7f\\\\\/:]/',$name) || str_starts_with($name,'.')) { throw new DomainException('미디어 파생 파일명을 확인하세요.'); }
        return $name;
    }
    private function id(mixed $id): int
    {
        if (!((is_int($id) && $id>0) || (is_string($id) && preg_match('/^[1-9][0-9]{0,17}$/D',$id)))) { throw new DomainException('첨부파일 자료 식별자를 확인하세요.'); }
        return (int)$id;
    }
    private function uploads(): array
    {
        if (!function_exists('wp_upload_dir') || !is_array($dir=wp_upload_dir(null,false)) || !is_string($dir['basedir']??null)
            || !is_string($dir['baseurl']??null) || !empty($dir['error'])) { throw new DomainException('WordPress 미디어 저장소를 확인하지 못했습니다.'); }
        return $dir;
    }
    private function load(string $class,string $relative): void
    {
        if (class_exists($class)) { return; }
        if (!defined('WP_PLUGIN_DIR')) { throw new DomainException('비활성 플러그인의 첨부 저장소 연결이 없습니다.'); }
        $root=realpath(WP_PLUGIN_DIR); $path=realpath(WP_PLUGIN_DIR.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative));
        if (!$root || !$path || is_link($path) || !str_starts_with(str_replace('\\','/',$path),rtrim(str_replace('\\','/',$root),'/').'/') || !is_file($path)) { throw new DomainException('플러그인의 첨부 저장소 코드를 찾지 못했습니다.'); }
        require_once $path;
        if (!class_exists($class)) { throw new DomainException('플러그인 첨부 저장소를 사용할 수 없습니다.'); }
    }
}
