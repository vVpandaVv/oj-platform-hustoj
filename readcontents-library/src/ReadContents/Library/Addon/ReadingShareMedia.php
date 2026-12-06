<?php
declare(strict_types=1);

namespace ReadContents\Library\Addon;

use DomainException;

/** The Plate editor records image captions, credits and per-choice feedback in the document. */
final class ReadingShareMedia
{
    private const TYPES = ['image/png'=>'png','image/jpeg'=>'jpg','image/gif'=>'gif','image/webp'=>'webp',
        'application/pdf'=>'pdf','video/mp4'=>'mp4','audio/mpeg'=>'mp3','audio/ogg'=>'ogg','video/webm'=>'webm'];

    private array $resources = [];

    public function transfer(array $value, int $actor, array &$files, bool $import, bool $asset = false): array
    {
        $type = $value['type'] ?? '';
        if (in_array($type,['img','image','audio','video','file','media_embed','media-embed'],true)) { $asset = true; }
        foreach ($value as $key => &$entry) {
            if (is_array($entry)) {
                $entry = $this->transfer($entry,$actor,$files,$import,$key === 'assets' || ($asset && is_int($key)));
            } elseif (is_string($entry) && $entry !== '' && (in_array($key,['src','thumbnail','poster'],true)
                || ($key === 'url' && $asset))) {
                if (!isset($this->resources[$entry])) {
                    $this->resources[$entry] = $import ? $this->restore($entry,$files) : $this->collect($entry,$actor,$files);
                }
                $entry = $this->resources[$entry];
            }
        }
        unset($entry);
        return $value;
    }

    private function collect(string $url, int $actor, array &$files): string
    {
        $id = attachment_url_to_postid($url);
        if (!$id || (int)get_post_field('post_author',$id) !== $actor && !current_user_can('edit_post',$id)) {
            throw new DomainException('읽기자료에 포함된 미디어 원본을 내보낼 권한이 없습니다.');
        }
        $dir = wp_upload_dir(null,false);
        $base = realpath($dir['basedir']);
        $path = realpath((string)get_attached_file($id));
        if (!$base || !$path || !str_starts_with($path,$base.DIRECTORY_SEPARATOR) || !is_file($path)
            || filesize($path)>16777216 || !is_string($bytes=file_get_contents($path))) {
            throw new DomainException('읽기자료의 필수 미디어 파일을 읽을 수 없습니다.');
        }
        $ext = $this->extension($bytes);
        $key = 'media/'.hash('sha256',$bytes).'.'.$ext;
        $files[$key] = $bytes;
        return 'assessment-file:'.$key;
    }

    private function extension(string $bytes): string
    {
        $image = @getimagesizefromstring($bytes);
        $mime = $image['mime'] ?? (class_exists('finfo') ? (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) : '');
        if (!isset(self::TYPES[$mime])) { throw new DomainException('이 형식의 읽기자료 미디어는 가져올 수 없습니다.'); }
        return self::TYPES[$mime];
    }

    private function restore(string $url, array $files): string
    {
        if (!preg_match('~\Aassessment-file:(media/([a-f0-9]{64})\.([a-z0-9]+))\z~D',$url,$m)
            || !isset($files[$m[1]]) || !hash_equals($m[2],hash('sha256',$files[$m[1]]))
            || $this->extension($files[$m[1]]) !== $m[3]) { throw new DomainException('읽기자료 미디어 파일이 누락되거나 손상되었습니다.'); }
        $token = bin2hex(random_bytes(16));
        $stagingName = 'reading-stage-'.$token.'.'.$m[3];
        $name = 'reading-'.$token.'.'.$m[3];
        $temporary = null;
        $hash = $m[2];
        // WordPress determines the upload directory and applies its upload policy before allocating the file.
        $plan = static function (string $filename, string $extension, string $dir) use ($stagingName, $hash, &$temporary): string {
            if ($filename !== $stagingName) { throw new DomainException('읽기자료 미디어의 저장 이름을 확인해 주세요.'); }
            $temporary = $dir.DIRECTORY_SEPARATOR.$filename;
            do_action('oj_assessment_share_plan_file', $temporary, $hash, true);
            return $filename;
        };
        add_filter('wp_unique_filename', $plan, PHP_INT_MAX, 3);
        try {
            $uploaded = wp_upload_bits($stagingName,null,$files[$m[1]]);
        } finally { remove_filter('wp_unique_filename', $plan, PHP_INT_MAX); }
        if (!empty($uploaded['error']) || $temporary === null || !is_file($temporary) || is_link($temporary)
            || realpath($uploaded['file']) !== realpath($temporary)) { throw new DomainException('읽기자료 미디어를 저장하지 못했습니다.'); }
        $path = dirname($temporary).DIRECTORY_SEPARATOR.$name;
        try {
            if (!hash_equals($hash, (string)hash_file('sha256', $temporary)) || file_exists($path) || is_link($path)) {
                throw new DomainException('읽기자료 미디어의 원본과 저장 경로를 확인해 주세요.');
            }
            do_action('oj_assessment_share_plan_file', $path, $hash);
            if (!rename($temporary, $path)) { throw new DomainException('읽기자료 미디어를 저장하지 못했습니다.'); }
        } finally { if (is_file($temporary) && !is_link($temporary)) unlink($temporary); }
        do_action('oj_assessment_share_on_rollback',static function () use ($path,$hash):void {
            if (is_file($path) && !is_link($path) && hash_file('sha256',$path)===$hash) { unlink($path); }
        });
        $mime = array_search($m[3],self::TYPES,true);
        $id = wp_insert_attachment(['post_title'=>basename($path),'post_mime_type'=>$mime,'post_status'=>'inherit'], $path, 0, true);
        if (is_wp_error($id) || !$id) { throw new DomainException('읽기자료 미디어를 등록하지 못했습니다.'); }
        return dirname($uploaded['url']).'/'.$name;
    }
}
