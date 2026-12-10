<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use Closure;
use DomainException;
use Throwable;
use ZipArchive;

/**
 * A disk-backed encrypted container. It does not authorize DB rows or file ownership.
 * The caller must supply an authorized context and reference-derived source roots, and recheck
 * authority before publishing or restoring. Existing OJDATA1 archives are intentionally unchanged.
 * ZIP64 is handled by libzip when configured limits exceed the ordinary ZIP size/count limits.
 */
final class ScopedBackupArchive
{
    public const FORMAT = 'oj.scoped-backup/2';
    /** Unencrypted, operator-chosen export for moving data to another server or external archiving. */
    public const PLAIN_FORMAT = 'oj.scoped-backup-plain/1';
    public const CHUNK_BYTES = 1048576;
    private const ENVELOPE_BYTES = 28; // 12-byte nonce, 16-byte GCM tag.
    private const MAX_JSON_VALUES = 131072;
    private const WORK_PREFIX = 'oj-scoped-backup-';
    private const DEFAULTS = [
        'maxArchiveBytes' => 2147483648,
        'maxPlainBytes' => 2147483648,
        'maxFiles' => 10000,
        'maxChunks' => 16384,
        'maxManifestBytes' => 8388608,
        'maxMetadataBytes' => 524288,
        'maxWorkBytes' => 6442450944,
        'maxActiveWorkspaces' => 16,
        'minFreeBytes' => 16777216,
    ];
    private string $workRoot;
    private array $limits;
    private array $activeLocks=[];

    public function __construct(string $privateWorkRoot, private readonly string $key, array $limits = [])
    {
        if (PHP_INT_SIZE < 8 || strlen($key) !== 32 || !class_exists(ZipArchive::class)) {
            throw new DomainException('백업 암호화 키와 64비트 PHP·ZIP 환경을 확인하세요.');
        }
        if (array_diff(array_keys($limits), array_keys(self::DEFAULTS))) {
            throw new DomainException('백업 작업 한도 설정을 확인하세요.');
        }
        $this->limits = $limits + self::DEFAULTS;
        foreach ($this->limits as $value) {
            if (!is_int($value) || $value < 1 || $value > intdiv(PHP_INT_MAX, 8)) {
                throw new DomainException('백업 작업 한도 설정을 확인하세요.');
            }
        }
        if ($this->limits['maxFiles'] > 1000000 || $this->limits['maxChunks'] > 1000000
            || $this->limits['maxManifestBytes'] > 67108864 || $this->limits['maxMetadataBytes'] > 4194304) {
            throw new DomainException('백업 목록과 메타데이터 한도가 너무 큽니다.');
        }
        $this->workRoot = self::directory($privateWorkRoot);
        // A caller cannot accidentally publish decrypted work beneath the normal WordPress root.
        if (defined('ABSPATH') && is_string(ABSPATH) && ($web = @realpath(ABSPATH)) !== false
            && self::within($this->workRoot, $web)) {
            throw new DomainException('백업 작업 폴더는 웹 공개 폴더 밖에 지정하세요.');
        }
    }

    /**
     * @param array<string,mixed> $context Exact installation/scope binding; no implicit actor authorization.
     * @param array<string,mixed> $metadata Private descriptive metadata, encrypted with the file inventory.
     * @param iterable<array{name:string,kind:string,path:string,root:string,expectedSha256?:string,expectedBytes?:int}> $sources
     * @return string A private archive path. Call cleanup() after delivery/expiry.
     */
    public function create(array $context, array $metadata, iterable $sources, bool $encrypted = true): string
    {
        $context = $this->context($context);
        $metadata = self::normalize($metadata);
        if (strlen(self::json($metadata)) > $this->limits['maxMetadataBytes']) {
            throw new DomainException('백업 설명이 허용 크기를 넘습니다.');
        }
        $input = []; $names = []; $total = 0; $chunkTotal = 0;
        foreach ($sources as $source) {
            if (count($input) >= $this->limits['maxFiles'] || !is_array($source)
                || array_diff(array_keys($source), ['name','kind','path','root','expectedSha256','expectedBytes'])
                || !isset($source['name'],$source['kind'],$source['path'],$source['root'])
                || !is_string($source['name']) || !is_string($source['kind'])
                || !is_string($source['path']) || !is_string($source['root'])) {
                throw new DomainException('백업 파일 목록을 확인하세요.');
            }
            self::logicalName($source['name']);
            if (isset($names[$source['name']]) || !in_array($source['kind'], ['data','attachment'], true)) {
                throw new DomainException('백업 파일 이름이나 종류가 중복되거나 올바르지 않습니다.');
            }
            $names[$source['name']] = true;
            [$path,$stat] = self::source($source['path'], $source['root']);
            if (array_key_exists('expectedSha256',$source) && (!is_string($source['expectedSha256']) || !preg_match('/^[a-f0-9]{64}$/D',$source['expectedSha256']))
                || array_key_exists('expectedBytes',$source) && (!is_int($source['expectedBytes']) || $source['expectedBytes']!==$stat['size'])) {
                throw new DomainException('백업 원본이 검증된 자료 원장과 다릅니다.');
            }
            $chunks = max(1, (int)ceil($stat['size'] / self::CHUNK_BYTES));
            if ($stat['size'] > $this->limits['maxPlainBytes'] - $total
                || $chunks > $this->limits['maxChunks'] - $chunkTotal) {
                throw new DomainException('백업 자료가 작업 크기 또는 청크 한도를 넘습니다.');
            }
            $total += $stat['size']; $chunkTotal += $chunks;
            $input[] = $source + ['resolved'=>$path,'stat'=>$stat,'chunks'=>$chunks];
        }
        $estimate = $total + $chunkTotal * (self::ENVELOPE_BYTES + 160) + $this->limits['maxManifestBytes'] + 4096;
        if ($estimate > $this->limits['maxArchiveBytes']) {
            throw new DomainException('백업 파일이 허용 크기를 넘습니다. 백업 범위나 작업 한도를 확인하세요.');
        }
        $work = $this->newWork($estimate * 2); $archive = $work . DIRECTORY_SEPARATOR . 'backup.ojpack';
        $zip = new ZipArchive(); $opened = false; $staged = [];
        try {
            if (@$zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new DomainException('백업 임시 파일을 만들지 못했습니다.');
            }
            $opened = true; $id = bin2hex(random_bytes(16)); $files = [];
            $scopeHash = hash('sha256', self::json($context));
            if (!$encrypted) { $files = $this->plainEntries($zip, $input, $work, $staged); }
            $format = self::json($encrypted ? ['format'=>self::FORMAT,'archiveId'=>$id,'chunkBytes'=>self::CHUNK_BYTES]
                : ['format'=>self::PLAIN_FORMAT,'archiveId'=>$id,'encrypted'=>false]);
            $formatPath = $this->stage($work, 'format', $format); $staged[] = $formatPath;
            self::add($zip, $formatPath, 'format.json');
            foreach ($encrypted ? $input : [] as $index => $source) {
                $fileId = sprintf('f%08x', $index); $bytes = 0; $hash = hash_init('sha256');
                $stream = @fopen($source['resolved'], 'rb');
                if (!is_resource($stream)) { throw new DomainException('백업 원본 파일을 읽지 못했습니다.'); }
                try {
                    self::sameStat($source['stat'], @fstat($stream));
                    for ($seq = 0; $seq < $source['chunks']; ++$seq) {
                        $want = min(self::CHUNK_BYTES, $source['stat']['size'] - $bytes);
                        $plain = self::readExactly($stream, $want);
                        $bytes += strlen($plain); hash_update($hash, $plain);
                        $blob = $this->encrypt($plain, $id, $fileId, self::aad($id,$scopeHash,$fileId,$seq,$source['chunks'],$source['stat']['size']));
                        $part = $this->stage($work, $fileId . '-' . $seq, $blob); $staged[] = $part;
                        self::add($zip, $part, self::chunkName($fileId, $seq));
                    }
                    if (@fread($stream, 1) !== '') { throw new DomainException('백업 중 원본 파일의 크기가 바뀌었습니다.'); }
                    self::sameStat($source['stat'], @fstat($stream));
                    [$fresh,$stat] = self::source($source['path'], $source['root']);
                    if (!self::samePath($fresh, $source['resolved'])) { throw new DomainException('백업 중 원본 파일 위치가 바뀌었습니다.'); }
                    self::sameStat($source['stat'], $stat);
                } finally { fclose($stream); }
                $digest=hash_final($hash);
                if (isset($source['expectedSha256']) && !hash_equals($source['expectedSha256'],$digest)) { throw new DomainException('백업 중 원본 지문이 자료 원장과 달라졌습니다.'); }
                $files[] = ['id'=>$fileId,'name'=>$source['name'],'kind'=>$source['kind'],'bytes'=>$bytes,
                    'sha256'=>$digest,'chunks'=>$source['chunks']];
            }
            $manifest = self::json(['format'=>self::FORMAT,'archiveId'=>$id,'context'=>$context,'metadata'=>$metadata,'files'=>$files]);
            if (strlen($manifest) > $this->limits['maxManifestBytes'] - self::ENVELOPE_BYTES) {
                throw new DomainException('백업 파일 목록이 허용 크기를 넘습니다.');
            }
            if ($encrypted) {
                $manifestPath = $this->stage($work, 'manifest', $this->encrypt($manifest,$id,'manifest',self::FORMAT . ':' . $id . ':manifest'));
                $staged[] = $manifestPath; self::add($zip, $manifestPath, 'manifest.bin');
            } else {
                $manifest = self::json(['format'=>self::PLAIN_FORMAT,'archiveId'=>$id,'encrypted'=>false,'context'=>$context,'metadata'=>$metadata,'files'=>$files]);
                $manifestPath = $this->stage($work, 'manifest', $manifest); $staged[] = $manifestPath;
                self::addCompressed($zip, $manifestPath, 'manifest.json');
            }
            if (!@$zip->close()) { throw new DomainException('백업 파일 생성을 마치지 못했습니다.'); }
            $opened = false;
            if (!$encrypted) {
                // ZipArchive reads plain sources at close(); reject a source that changed after hashing.
                foreach ($input as $source) {
                    [$fresh,$stat] = self::source($source['path'], $source['root']);
                    if (!self::samePath($fresh, $source['resolved'])) { throw new DomainException('백업 중 원본 파일 위치가 바뀌었습니다.'); }
                    self::sameStat($source['stat'], $stat);
                }
            }
            clearstatcache(true, $archive);
            $size = @filesize($archive);
            if (!is_int($size) || $size > $this->limits['maxArchiveBytes'] || !@chmod($archive,0600)) {
                throw new DomainException('백업 파일 크기 또는 비공개 저장 권한을 확인하세요.');
            }
            foreach ($staged as $file) { if (!@unlink($file)) { throw new DomainException('백업 작업 파일을 정리하지 못했습니다.'); } }
            return $archive;
        } catch (Throwable $error) {
            if ($opened) { @$zip->close(); }
            $this->releaseWork($work);
            try { $this->cleanup($work); } catch (Throwable) { /* Private failed work may be retried by the expiry cleaner. */ }
            throw $error;
        } finally { $this->releaseWork($work); }
    }

    /**
     * @param array<string,mixed>|Closure(array,array):bool $expectedContext Exact context or authoritative scope check.
     * @return array{context:array,metadata:array,files:array,workDirectory:string}
     */
    public function open(string $archivePath, array|Closure $expectedContext): array
    {
        $path = self::regularFile($archivePath); $size = @filesize($path);
        if (!is_int($size) || $size < 22 || $size > $this->limits['maxArchiveBytes']) {
            throw new DomainException('백업 파일 크기를 확인하세요.');
        }
        self::zipBoundary($path);
        $zip = new ZipArchive();
        if (@$zip->open($path, ZipArchive::CHECKCONS) !== true) { throw new DomainException('백업 ZIP 구조를 확인하세요.'); }
        $work = null; $sourceLease=null;
        try {
            $sourceLease=$this->sourceLease($path);
            $inventory = $this->inventory($zip);
            $format = self::decode(self::entry($zip,'format.json',512));
            if (array_keys($format) !== ['archiveId','chunkBytes','format'] || $format['format'] !== self::FORMAT
                || $format['chunkBytes'] !== self::CHUNK_BYTES || !is_string($format['archiveId'])
                || !preg_match('/^[a-f0-9]{32}$/D',$format['archiveId'])) {
                throw new DomainException('지원하지 않는 백업 형식입니다.');
            }
            $id = $format['archiveId'];
            $manifest = self::decode($this->decrypt(self::entry($zip,'manifest.bin',$this->limits['maxManifestBytes']),
                $id,'manifest',self::FORMAT . ':' . $id . ':manifest'));
            if (array_keys($manifest) !== ['archiveId','context','files','format','metadata']
                || $manifest['format'] !== self::FORMAT || $manifest['archiveId'] !== $id
                || !is_array($manifest['context']) || !is_array($manifest['metadata']) || !is_array($manifest['files'])
                || !array_is_list($manifest['files']) || count($manifest['files']) > $this->limits['maxFiles']) {
                throw new DomainException('백업 목록 형식을 확인하세요.');
            }
            $context = $this->context($manifest['context']); $metadata = self::normalize($manifest['metadata']);
            if (strlen(self::json($metadata)) > $this->limits['maxMetadataBytes']) { throw new DomainException('백업 설명이 허용 크기를 넘습니다.'); }
            $allowed = $expectedContext instanceof Closure ? $expectedContext($context,$metadata) === true
                : hash_equals(hash('sha256',self::json($this->context($expectedContext))),hash('sha256',self::json($context)));
            if (!$allowed) { throw new DomainException('이 설치와 현재 권한 범위에 속하는 백업만 열 수 있습니다.'); }
            $expected = ['format.json'=>true,'manifest.bin'=>true]; $names = []; $total = 0; $chunkTotal = 0;
            foreach ($manifest['files'] as $index => $file) {
                if (!is_array($file) || array_keys($file) !== ['bytes','chunks','id','kind','name','sha256']
                    || $file['id'] !== sprintf('f%08x',$index) || !is_string($file['name'])
                    || !is_string($file['kind']) || !in_array($file['kind'],['data','attachment'],true)
                    || !is_int($file['bytes']) || $file['bytes'] < 0 || !is_int($file['chunks'])
                    || $file['chunks'] !== max(1,(int)ceil($file['bytes']/self::CHUNK_BYTES))
                    || !is_string($file['sha256']) || !preg_match('/^[a-f0-9]{64}$/D',$file['sha256'])) {
                    throw new DomainException('백업 파일 목록이 올바르지 않습니다.');
                }
                self::logicalName($file['name']);
                if (isset($names[$file['name']]) || $file['bytes'] > $this->limits['maxPlainBytes'] - $total
                    || $file['chunks'] > $this->limits['maxChunks'] - $chunkTotal) {
                    throw new DomainException('백업 파일 목록이 중복되거나 작업 한도를 넘습니다.');
                }
                $names[$file['name']] = true; $total += $file['bytes']; $chunkTotal += $file['chunks'];
                for ($seq=0;$seq<$file['chunks'];++$seq) { $expected[self::chunkName($file['id'],$seq)] = true; }
            }
            if (array_diff_key($inventory,$expected) || array_diff_key($expected,$inventory)) {
                throw new DomainException('백업 청크가 빠졌거나 허용하지 않은 파일이 있습니다.');
            }
            $work = $this->newWork($total); $files = [];
            $scopeHash = hash('sha256',self::json($context));
            foreach ($manifest['files'] as $file) {
                $target = $work . DIRECTORY_SEPARATOR . 'plain-' . $file['id'] . '.data';
                $stream = @fopen($target,'xb');
                if (!is_resource($stream) || !@chmod($target,0600)) { if (is_resource($stream)) { fclose($stream); } throw new DomainException('복구 검사용 비공개 작업 파일을 만들지 못했습니다.'); }
                $hash = hash_init('sha256'); $written = 0;
                try {
                    for ($seq=0;$seq<$file['chunks'];++$seq) {
                        $want = min(self::CHUNK_BYTES,$file['bytes']-$written);
                        $blob = self::entry($zip,self::chunkName($file['id'],$seq),$want+self::ENVELOPE_BYTES);
                        if (strlen($blob) !== $want+self::ENVELOPE_BYTES) { throw new DomainException('백업 청크의 크기가 다릅니다.'); }
                        $plain = $this->decrypt($blob,$id,$file['id'],self::aad($id,$scopeHash,$file['id'],$seq,$file['chunks'],$file['bytes']));
                        if (strlen($plain) !== $want) { throw new DomainException('백업 청크의 원본 크기가 다릅니다.'); }
                        self::write($stream,$plain); hash_update($hash,$plain); $written += strlen($plain);
                    }
                    if (!@fflush($stream)) { throw new DomainException('복구 검사 파일을 저장하지 못했습니다.'); }
                } finally { fclose($stream); }
                if ($written !== $file['bytes'] || !hash_equals($file['sha256'],hash_final($hash))) {
                    throw new DomainException('백업 원본의 크기 또는 지문이 다릅니다.');
                }
                $files[] = ['name'=>$file['name'],'kind'=>$file['kind'],'path'=>$target,'bytes'=>$written,'sha256'=>$file['sha256']];
            }
            return ['context'=>$context,'metadata'=>$metadata,'files'=>$files,'workDirectory'=>$work];
        } catch (Throwable $error) {
            if ($work !== null) { $this->releaseWork($work); try { $this->cleanup($work); } catch (Throwable) {} }
            throw $error;
        } finally {
            $zip->close(); if ($work!==null) { $this->releaseWork($work); }
            if (is_resource($sourceLease)) { @flock($sourceLease,LOCK_UN); fclose($sourceLease); }
        }
    }

    /** Only this engine's flat, random work directories may be removed; never source or user backup paths. */
    public function cleanup(string $workDirectoryOrArchivePath): void
    {
        $path = $workDirectoryOrArchivePath;
        if (@is_file($path)) {
            if (basename($path) !== 'backup.ojpack' || @is_link($path)) { throw new DomainException('백업 정리 경로를 확인하세요.'); }
            $path = dirname($path);
        }
        $directory = @realpath($path);
        if (!is_string($directory) || @is_link($path) || !self::samePath(dirname($directory),$this->workRoot)
            || !preg_match('/^'.self::WORK_PREFIX.'[a-f0-9]{32}$/D',basename($directory))) {
            throw new DomainException('백업 정리 경로를 확인하세요.');
        }
        $lock=$this->lock();
        try {
            $this->claim($directory);
            $active=$this->workLease($directory,LOCK_EX,true);
            if (!is_resource($active)) { throw new DomainException('사용 중인 백업 작업은 정리할 수 없습니다.'); }
            @flock($active,LOCK_UN); fclose($active); $this->removeWork($directory);
        } finally { @flock($lock,LOCK_UN); fclose($lock); }
    }

    /** Recover abandoned jobs only after an authenticated 24-hour age and an unused work lease. */
    public function cleanupExpired(): int
    {
        $lock=$this->lock(); $removed=0;
        try {
            foreach (new \DirectoryIterator($this->workRoot) as $entry) {
                if (!preg_match('/^'.self::WORK_PREFIX.'[a-f0-9]{32}$/D',$entry->getFilename()) || $entry->isLink() || !$entry->isDir()) { continue; }
                $directory=$entry->getPathname();
                try { $claim=$this->claimInfo($directory); } catch (DomainException) { continue; }
                if ($claim['created']>time()-86400) { continue; }
                $active=$this->workLease($directory,LOCK_EX,true);
                if (!is_resource($active)) { continue; }
                // All lease acquisition also takes the global lock; closing the Windows file
                // handle here cannot admit a new reader before the flat removal finishes.
                @flock($active,LOCK_UN); fclose($active); $this->removeWork($directory); ++$removed;
            }
            return $removed;
        } finally { @flock($lock,LOCK_UN); fclose($lock); }
    }
    private function removeWork(string $directory): void
    {
        $items=@scandir($directory);
        if (!is_array($items)) { throw new DomainException('백업 작업 폴더를 정리하지 못했습니다.'); }
        foreach ($items as $item) {
            if ($item==='.' || $item==='..' || $item==='.reserved' || $item==='.active') { continue; }
            $file=$directory.DIRECTORY_SEPARATOR.$item;
            if ((!@is_link($file) && !@is_file($file)) || !@unlink($file)) { throw new DomainException('백업 작업 파일을 정리하지 못했습니다.'); }
        }
        // Retain the authenticated ownership marker if an open/locked payload prevented cleanup.
        if (!@unlink($directory.DIRECTORY_SEPARATOR.'.active') || !@unlink($directory.DIRECTORY_SEPARATOR.'.reserved') || !@rmdir($directory)) { throw new DomainException('백업 작업 폴더를 정리하지 못했습니다.'); }
    }

    private function inventory(ZipArchive $zip): array
    {
        if ($zip->numFiles < 2 || $zip->numFiles > $this->limits['maxChunks'] + 2 || $zip->getArchiveComment() !== '') {
            throw new DomainException('백업 ZIP 항목 수와 설명을 확인하세요.');
        }
        $found=[];
        for ($i=0;$i<$zip->numFiles;++$i) {
            $stat=$zip->statIndex($i,ZipArchive::FL_UNCHANGED); $name=$stat['name']??null; $opsys=0; $attributes=0;
            if (!is_string($name) || !preg_match('#^(?:format\.json|manifest\.bin|chunks/f[0-9a-f]{8}/[0-9a-f]{8}\.bin)$#D',$name)
                || isset($found[$name]) || !is_int($stat['size']??null) || $stat['size']<0 || ($stat['comp_method']??-1)!==ZipArchive::CM_STORE
                || ($stat['encryption_method']??0)!==0 || $zip->getCommentIndex($i)!==''
                || !$zip->getExternalAttributesIndex($i,$opsys,$attributes)) {
                throw new DomainException('백업 ZIP 경로·중복·압축 형식을 확인하세요.');
            }
            $type=($attributes>>16)&0170000;
            if ($type!==0 && $type!==0100000) { throw new DomainException('백업에는 일반 파일만 포함할 수 있습니다.'); }
            $max=$name==='format.json'?512:($name==='manifest.bin'?$this->limits['maxManifestBytes']:self::CHUNK_BYTES+self::ENVELOPE_BYTES);
            if ($stat['size']>$max || ($stat['comp_size']??-1)!==$stat['size']) { throw new DomainException('백업 ZIP 항목 크기를 확인하세요.'); }
            $found[$name]=true;
        }
        return $found;
    }

    private function context(array $context): array
    {
        if (!$context || array_is_list($context)) { throw new DomainException('백업의 설치와 권한 범위를 지정하세요.'); }
        $context=self::normalize($context);
        if (strlen(self::json($context))>65536) { throw new DomainException('백업 권한 범위 설명이 너무 큽니다.'); }
        return $context;
    }
    private static function normalize(array $data,int $depth=0): array
    {
        if ($depth>24) { throw new DomainException('백업 설명 구조가 너무 깊습니다.'); }
        if (!array_is_list($data)) {
            foreach (array_keys($data) as $key) { if (!is_string($key)) { throw new DomainException('백업 설명의 키를 확인하세요.'); } }
            ksort($data,SORT_STRING);
        }
        foreach ($data as &$value) {
            if (is_array($value)) { $value=self::normalize($value,$depth+1); }
            elseif (!is_string($value) && !is_int($value) && !is_bool($value) && $value!==null) { throw new DomainException('백업 설명에는 문자열·정수·목록만 사용할 수 있습니다.'); }
        }
        unset($value); return $data;
    }
    private static function json(array $data): string
    {
        try {
            $json=json_encode(self::normalize($data),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            self::jsonComplexity($json); return $json;
        }
        catch (Throwable $error) { throw new DomainException('백업 설명을 JSON으로 처리하지 못했습니다.',0,$error); }
    }
    private static function decode(string $value): array
    {
        self::jsonComplexity($value);
        try { $data=json_decode($value,true,32,JSON_THROW_ON_ERROR); }
        catch (Throwable $error) { throw new DomainException('백업 목록을 읽지 못했습니다.',0,$error); }
        if (!is_array($data) || array_is_list($data)) { throw new DomainException('백업 목록 형식을 확인하세요.'); }
        return self::normalize($data);
    }
    /** A byte ceiling alone does not bound json_decode's allocation for millions of tiny values. */
    private static function jsonComplexity(string $json): void
    {
        $quoted=false; $escaped=false; $values=0; $length=strlen($json);
        for ($i=0;$i<$length;++$i) {
            $char=$json[$i];
            if ($quoted) {
                if ($escaped) { $escaped=false; }
                elseif ($char==='\\') { $escaped=true; }
                elseif ($char==='"') { $quoted=false; }
                continue;
            }
            if ($char==='"') { $quoted=true; }
            if (($char===',' || $char===':' || $char==='[' || $char==='{') && ++$values>self::MAX_JSON_VALUES) {
                throw new DomainException('백업 설명과 파일 목록의 항목 수가 너무 많습니다.');
            }
        }
    }
    private static function logicalName(string $name): void
    {
        if ($name==='' || strlen($name)>512 || preg_match('//u',$name)!==1 || preg_match('/[\x00-\x1f\x7f\\\\:]/',$name)
            || array_intersect(explode('/',$name),['','.','..'])) { throw new DomainException('백업 파일의 논리 경로를 확인하세요.'); }
    }
    private static function directory(string $path): string
    {
        if ($path==='' || str_contains($path,"\0") || @is_link($path) || !is_string($real=@realpath($path)) || !@is_dir($real)) {
            throw new DomainException('비공개 백업 작업 폴더를 확인하세요.');
        }
        return rtrim($real,'/\\');
    }
    private static function regularFile(string $path): string
    {
        clearstatcache(true,$path);
        if ($path==='' || str_contains($path,"\0") || @is_link($path) || !is_string($real=@realpath($path)) || !@is_file($real)) {
            throw new DomainException('백업 원본 파일을 확인하세요.');
        }
        $stat=@lstat($path);
        if (!is_array($stat) || ($stat['mode']&0170000)!==0100000) { throw new DomainException('일반 백업 원본 파일만 읽을 수 있습니다.'); }
        return $real;
    }
    private static function source(string $path,string $root): array
    {
        $base=self::directory($root); $real=self::regularFile($path);
        if (!self::within($real,$base) || self::samePath($real,$base)) { throw new DomainException('백업 원본이 허용된 저장소 밖에 있습니다.'); }
        // Validate every source component before opening; realpath alone would follow internal links.
        $lexical=str_replace(['/', '\\'],DIRECTORY_SEPARATOR,$path);
        $baseLexical=str_replace(['/', '\\'],DIRECTORY_SEPARATOR,rtrim($root,'/\\'));
        if (!self::within($lexical,$baseLexical)) { throw new DomainException('백업 원본 경로를 확인하세요.'); }
        $relative=substr($lexical,strlen($baseLexical)+1); $current=$baseLexical;
        foreach (explode(DIRECTORY_SEPARATOR,$relative) as $part) {
            if ($part==='' || $part==='.' || $part==='..') { throw new DomainException('백업 원본 경로를 확인하세요.'); }
            $current.=DIRECTORY_SEPARATOR.$part;
            if (@is_link($current)) { throw new DomainException('연결된 파일이나 폴더는 백업 원본으로 사용할 수 없습니다.'); }
        }
        clearstatcache(true,$real); $stat=@lstat($real);
        if (!is_array($stat) || !is_int($stat['size']) || $stat['size']<0) { throw new DomainException('백업 원본 크기를 확인하세요.'); }
        return [$real,$stat];
    }
    private static function sameStat(array $expected,mixed $actual): void
    {
        if (!is_array($actual)) { throw new DomainException('백업 중 원본 상태를 확인하지 못했습니다.'); }
        foreach (['dev','ino','mode','size','mtime','ctime'] as $key) {
            if (($expected[$key]??null)!==($actual[$key]??null)) { throw new DomainException('백업 중 원본 파일이 변경되었습니다. 다시 시작하세요.'); }
        }
    }
    private static function samePath(string $a,string $b): bool
    {
        $a=str_replace('\\','/',rtrim($a,'/\\')); $b=str_replace('\\','/',rtrim($b,'/\\'));
        return PHP_OS_FAMILY==='Windows'?strcasecmp($a,$b)===0:$a===$b;
    }
    private static function within(string $path,string $root): bool
    {
        $path=str_replace('\\','/',rtrim($path,'/\\')); $root=str_replace('\\','/',rtrim($root,'/\\'));
        $prefix=$root.'/';
        return self::samePath($path,$root) || (PHP_OS_FAMILY==='Windows'
            ? strncasecmp($path,$prefix,strlen($prefix))===0
            : str_starts_with($path,$prefix));
    }
    private function newWork(int $reservation): string
    {
        $this->cleanupExpired();
        $lock=$this->lock();
        try {
            $items=new \DirectoryIterator($this->workRoot); $reserved=0; $active=0;
            foreach ($items as $entry) {
                $item=$entry->getFilename();
                if (!preg_match('/^'.self::WORK_PREFIX.'[a-f0-9]{32}$/D',$item)) { continue; }
                $work=$this->workRoot.DIRECTORY_SEPARATOR.$item;
                if (@is_link($work) || !@is_dir($work)) { continue; }
                // A crash before writing the signed marker may leave an empty directory. It is
                // not authenticated engine data: never delete it, and do not permanently count
                // it as a live reservation. Its actual bytes still reduce disk_free_space.
                try { $value=$this->claim($work); } catch (DomainException) { continue; }
                if (++$active>=$this->limits['maxActiveWorkspaces']) { throw new DomainException('동시 백업 작업 한도를 넘습니다. 기존 작업을 먼저 마치세요.'); }
                if ($value>$this->limits['maxWorkBytes']-$reserved) { throw new DomainException('남은 비공개 백업 작업을 먼저 정리하세요.'); }
                $reserved+=$value;
            }
            if ($active>=$this->limits['maxActiveWorkspaces'] || $reservation>$this->limits['maxWorkBytes']-$reserved) {
                throw new DomainException('동시 백업 작업 또는 비공개 작업 공간 한도를 넘습니다. 기존 작업을 먼저 마치세요.');
            }
            // Space already consumed by other jobs is reflected by disk_free_space. Reserve their
            // full allowance as well so simultaneous writers cannot spend the same remaining bytes.
            $this->freeSpace($reservation+$reserved);
            $path=$this->workRoot.DIRECTORY_SEPARATOR.self::WORK_PREFIX.bin2hex(random_bytes(16));
            if (!@mkdir($path,0700)) { throw new DomainException('비공개 백업 작업 폴더를 만들지 못했습니다.'); }
            try {
                if (!@chmod($path,0700)) { throw new DomainException('비공개 백업 작업 권한을 설정하지 못했습니다.'); }
                $claim=$path.DIRECTORY_SEPARATOR.'.reserved'; $stream=@fopen($claim,'xb');
                if (!is_resource($stream)) { throw new DomainException('백업 작업 공간을 예약하지 못했습니다.'); }
                try {
                    if (!@chmod($claim,0600)) { throw new DomainException('백업 예약 파일 권한을 설정하지 못했습니다.'); }
                    $created=time(); self::write($stream,$reservation.':'.$created.':'.$this->claimTag($path,$reservation,$created));
                }
                finally { fclose($stream); }
                $activePath=$path.DIRECTORY_SEPARATOR.'.active'; $active=@fopen($activePath,'xb');
                if (!is_resource($active) || !@chmod($activePath,0600) || !@flock($active,LOCK_EX|LOCK_NB)) {
                    if (is_resource($active)) { fclose($active); } throw new DomainException('백업 작업 사용 잠금을 설정하지 못했습니다.');
                }
                $this->activeLocks[$path]=$active;
                return $path;
            } catch (Throwable $error) {
                if (isset($activePath) && @is_file($activePath)) { @unlink($activePath); }
                if (isset($claim) && @is_file($claim)) { @unlink($claim); } @rmdir($path); throw $error;
            }
        } finally { @flock($lock,LOCK_UN); fclose($lock); }
    }
    private function claim(string $directory): int
    { return $this->claimInfo($directory)['bytes']; }
    private function claimInfo(string $directory): array
    {
        $path=$directory.DIRECTORY_SEPARATOR.'.reserved'; $stat=@lstat($path);
        if (@is_link($path) || !is_array($stat) || ($stat['mode']&0170000)!==0100000 || $stat['size']>105
            || !is_string($value=@file_get_contents($path)) || !preg_match('/^(0|[1-9][0-9]{0,18}):([1-9][0-9]{8,10}):([a-f0-9]{64})$/D',$value,$parts)
            || (string)($bytes=(int)$parts[1])!==$parts[1] || ($created=(int)$parts[2])>time()+300
            || !hash_equals($this->claimTag($directory,$bytes,$created),$parts[3])) {
            throw new DomainException('이 백업 엔진에서 만든 작업 폴더인지 확인하지 못했습니다.');
        }
        return ['bytes'=>$bytes,'created'=>$created];
    }
    private function claimTag(string $directory,int $bytes,int $created): string
    {
        $path=str_replace('\\','/',$directory);
        if (PHP_OS_FAMILY==='Windows') { $path=strtolower($path); }
        return hash_hmac('sha256',self::FORMAT.':workspace:'.$path.':'.$bytes.':'.$created,$this->key);
    }
    private function releaseWork(string $directory): void
    {
        if (!isset($this->activeLocks[$directory])) { return; }
        $stream=$this->activeLocks[$directory]; unset($this->activeLocks[$directory]);
        if (is_resource($stream)) { @flock($stream,LOCK_UN); fclose($stream); }
    }
    private function workLease(string $directory,int $mode,bool $createMissing=false)
    {
        $path=$directory.DIRECTORY_SEPARATOR.'.active'; $stat=@lstat($path);
        if ($stat===false && $createMissing && !@is_link($path)) {
            $fresh=@fopen($path,'xb');
            if (!is_resource($fresh)) { return false; }
            if (!@chmod($path,0600)) { fclose($fresh); return false; } fclose($fresh); $stat=@lstat($path);
        }
        if (@is_link($path) || !is_array($stat) || ($stat['mode']&0170000)!==0100000) { return false; }
        $stream=@fopen($path,'r+b');
        if (!is_resource($stream)) { return false; }
        if (!@flock($stream,$mode|LOCK_NB)) { fclose($stream); return false; }
        return $stream;
    }
    private function sourceLease(string $archive)
    {
        $directory=dirname($archive);
        if (basename($archive)!=='backup.ojpack' || !self::samePath(dirname($directory),$this->workRoot)
            || !preg_match('/^'.self::WORK_PREFIX.'[a-f0-9]{32}$/D',basename($directory))) { return null; }
        $lock=$this->lock();
        try {
            $this->claim($directory); $lease=$this->workLease($directory,LOCK_SH);
            if (!is_resource($lease)) { throw new DomainException('백업 원본이 다른 작업에서 사용 중이거나 만료되었습니다.'); }
            return $lease;
        } finally { @flock($lock,LOCK_UN); fclose($lock); }
    }
    private function lock()
    {
        $path=$this->workRoot.DIRECTORY_SEPARATOR.'.oj-scoped-backup.lock';
        if (@is_link($path)) { throw new DomainException('백업 작업 잠금 경로를 확인하세요.'); }
        $stat=@lstat($path);
        if (is_array($stat) && ($stat['mode']&0170000)!==0100000) { throw new DomainException('백업 작업 잠금은 일반 파일이어야 합니다.'); }
        $stream=@fopen($path,'c+b');
        if (!is_resource($stream)) { throw new DomainException('백업 작업 잠금을 만들지 못했습니다.'); }
        if (!@chmod($path,0600) || !@flock($stream,LOCK_EX)) {
            fclose($stream); throw new DomainException('백업 작업 잠금을 설정하지 못했습니다.');
        }
        return $stream;
    }
    private function freeSpace(int $bytes): void
    {
        $free=@disk_free_space($this->workRoot);
        if ((!is_float($free) && !is_int($free)) || $free<$bytes+$this->limits['minFreeBytes']) { throw new DomainException('백업 작업 폴더의 디스크 여유를 확인하세요.'); }
    }
    private function stage(string $work,string $name,string $bytes): string
    {
        $path=$work.DIRECTORY_SEPARATOR.'cipher-'.$name.'.bin'; $stream=@fopen($path,'xb');
        if (!is_resource($stream)) { throw new DomainException('백업 청크를 저장하지 못했습니다.'); }
        try { if (!@chmod($path,0600)) { throw new DomainException('백업 청크의 비공개 권한을 설정하지 못했습니다.'); } self::write($stream,$bytes); }
        finally { fclose($stream); }
        return $path;
    }
    private static function write($stream,string $data): void
    {
        $at=0; $size=strlen($data);
        while ($at<$size) { $n=@fwrite($stream,substr($data,$at)); if (!is_int($n) || $n<1) { throw new DomainException('백업 작업 파일을 저장하지 못했습니다.'); } $at+=$n; }
    }
    private static function readExactly($stream,int $bytes): string
    {
        $out='';
        while (strlen($out)<$bytes) { $part=@fread($stream,$bytes-strlen($out)); if (!is_string($part) || $part==='') { throw new DomainException('백업 파일을 끝까지 읽지 못했습니다.'); } $out.=$part; }
        return $out;
    }
    /** Plain export: each source is stored once under its logical name and hashed for the manifest. */
    private function plainEntries(ZipArchive $zip, array $input, string $work, array &$staged): array
    {
        $files = [];
        foreach ($input as $index => $source) {
            $stream = @fopen($source['resolved'], 'rb');
            if (!is_resource($stream)) { throw new DomainException('백업 원본 파일을 읽지 못했습니다.'); }
            try {
                self::sameStat($source['stat'], @fstat($stream));
                $hash = hash_init('sha256'); $bytes = 0;
                while ($bytes < $source['stat']['size']) {
                    $plain = self::readExactly($stream, min(self::CHUNK_BYTES, $source['stat']['size'] - $bytes));
                    $bytes += strlen($plain); hash_update($hash, $plain);
                }
                if (@fread($stream, 1) !== '') { throw new DomainException('백업 중 원본 파일의 크기가 바뀌었습니다.'); }
            } finally { fclose($stream); }
            $digest = hash_final($hash);
            if (isset($source['expectedSha256']) && !hash_equals($source['expectedSha256'],$digest)) { throw new DomainException('백업 중 원본 지문이 자료 원장과 달라졌습니다.'); }
            self::addCompressed($zip, $source['resolved'], $source['name']);
            $files[] = ['id'=>sprintf('f%08x', $index),'name'=>$source['name'],'kind'=>$source['kind'],'bytes'=>$bytes,'sha256'=>$digest];
        }
        $readme = $this->stage($work, 'readme', "OJ Platform data export (unencrypted)

"
            . "manifest.json lists every table file (data/*.jsonl, one JSON object per row) and attachment with its SHA-256.
"
            . "This file may contain student records. Store and transfer it only through access-controlled channels.
");
        $staged[] = $readme; self::addCompressed($zip, $readme, 'README.txt');
        return $files;
    }
    private static function addCompressed(ZipArchive $zip,string $path,string $name): void
    {
        if (!@$zip->addFile($path,$name) || !@$zip->setCompressionName($name,ZipArchive::CM_DEFLATE)
            || !@$zip->setExternalAttributesName($name,ZipArchive::OPSYS_UNIX,0100600<<16)) { throw new DomainException('백업 ZIP 항목을 만들지 못했습니다.'); }
    }
    private static function add(ZipArchive $zip,string $path,string $name): void
    {
        if (!@$zip->addFile($path,$name) || !@$zip->setCompressionName($name,ZipArchive::CM_STORE)
            || !@$zip->setExternalAttributesName($name,ZipArchive::OPSYS_UNIX,0100600<<16)
            || !@$zip->setMtimeName($name,315532800)) { throw new DomainException('백업 ZIP 항목을 만들지 못했습니다.'); }
    }
    private static function entry(ZipArchive $zip,string $name,int $max): string
    {
        $stat=$zip->statName($name); $stream=@$zip->getStream($name);
        if (!is_array($stat) || !is_int($stat['size']) || $stat['size']>$max || !is_resource($stream)) { if (is_resource($stream)) { fclose($stream); } throw new DomainException('백업 ZIP 항목을 읽지 못했습니다.'); }
        try { $data=self::readExactly($stream,$stat['size']); if (@fread($stream,1)!=='') { throw new DomainException('백업 ZIP 항목 크기가 다릅니다.'); } return $data; }
        finally { fclose($stream); }
    }
    private function encrypt(string $plain,string $archiveId,string $part,string $aad): string
    {
        $nonce=random_bytes(12); $tag=''; $key=hash_hkdf('sha256',$this->key,32,self::FORMAT.':'.$part,$archiveId);
        $cipher=openssl_encrypt($plain,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$nonce,$tag,$aad,16);
        if (!is_string($cipher) || strlen($tag)!==16) { throw new DomainException('백업 청크를 암호화하지 못했습니다.'); }
        return $nonce.$tag.$cipher;
    }
    private function decrypt(string $blob,string $archiveId,string $part,string $aad): string
    {
        if (strlen($blob)<self::ENVELOPE_BYTES) { throw new DomainException('백업 암호화 청크가 잘렸습니다.'); }
        $key=hash_hkdf('sha256',$this->key,32,self::FORMAT.':'.$part,$archiveId);
        $plain=openssl_decrypt(substr($blob,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($blob,0,12),substr($blob,12,16),$aad);
        if (!is_string($plain)) { throw new DomainException('다른 설치의 백업이거나 암호화 청크가 변경되었습니다.'); }
        return $plain;
    }
    private static function chunkName(string $id,int $sequence): string { return 'chunks/'.$id.'/'.sprintf('%08x',$sequence).'.bin'; }
    private static function aad(string $id,string $scopeHash,string $file,int $seq,int $chunks,int $bytes): string
    { return self::json([self::FORMAT,$id,$scopeHash,$file,$seq,$chunks,$bytes]); }
    private static function zipBoundary(string $path): void
    {
        $stream=@fopen($path,'rb');
        if (!is_resource($stream)) { throw new DomainException('백업 파일을 열지 못했습니다.'); }
        try {
            if (self::readExactly($stream,4)!=="PK\x03\x04" || @fseek($stream,-22,SEEK_END)!==0) { throw new DomainException('백업 ZIP 경계를 확인하세요.'); }
            $end=self::readExactly($stream,22);
            if (substr($end,0,4)!=="PK\x05\x06" || substr($end,4,4)!=="\0\0\0\0" || substr($end,20,2)!=="\0\0") { throw new DomainException('분할 또는 추가 설명이 있는 ZIP은 백업으로 사용할 수 없습니다.'); }
        } finally { fclose($stream); }
    }
}
