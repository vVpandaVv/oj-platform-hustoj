<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemImage;
use DomainException;

/** Transport the images embedded by the problem editor without fetching arbitrary URLs. */
final class AssessmentProblemImages
{
    public static function transfer(array $texts, array &$files, bool $import): array
    {
        $resolved = [];
        $replace = static function (array $match) use (&$files, &$resolved, $import): string {
            $url = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!isset($resolved[$url])) {
                $uploads = wp_upload_dir(null, false);
                $prefix = rtrim((string)$uploads['baseurl'], '/') . '/oj-platform/problem-images/';
                $folder = rtrim((string)$uploads['basedir'], '/\\') . '/oj-platform/problem-images/';
                if (!empty($uploads['error'])) { throw new DomainException('문제 이미지 저장소를 열 수 없습니다.'); }
                if ($import) {
                    if (!preg_match('/\Aoj-image:([a-f0-9]{64})\z/D', $url, $hash)
                        || !isset($files['images/' . $hash[1]]) || hash('sha256', $files['images/' . $hash[1]]) !== $hash[1]) {
                        throw new DomainException('평가의 문제 이미지가 누락되었습니다.');
                    }
                    $image = ProblemImage::fromBytes($files['images/' . $hash[1]]);
                    $stored = WordPressProblemImageStore::fromGlobals()->store($image);
                    $path = $folder . substr($stored, strlen($prefix));
                    if (!\CodingPanda\OjPlatform\Shared\Assessment\ImportWrites::active()) {
                        do_action('oj_assessment_share_on_rollback', static function () use ($path): void {
                            if (is_file($path) && !unlink($path)) { throw new DomainException('임시 그림을 정리하지 못했습니다.'); }
                        });
                    }
                    $resolved[$url] = $stored;
                } else {
                    $relative = str_starts_with($url, $prefix) ? substr($url, strlen($prefix)) : '';
                    if (!preg_match('~\A[0-9]{4}/[0-9]{2}/[a-f0-9]{24}\.(?:png|jpe?g|webp|gif)\z~D', $relative)) {
                        throw new DomainException('이 문제에 포함된 이미지 원본을 내보낼 수 없습니다.');
                    }
                    $root = realpath($folder);
                    $path = realpath($folder . $relative);
                    if (!$path || !$root || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)
                        || filesize($path) > ProblemImage::MAX_BYTES || !is_string($bytes = file_get_contents($path))) {
                        throw new DomainException('필수 문제 그림 파일을 찾지 못했습니다.');
                    }
                    ProblemImage::fromBytes($bytes);
                    $hash = hash('sha256',$bytes);
                    $files['images/' . $hash] = $bytes;
                    $resolved[$url] = 'oj-image:' . $hash;
                }
            }
            return $match[1] . $resolved[$url] . $match[3];
        };
        array_walk_recursive($texts, static function (&$value) use ($replace): void {
            if (!is_string($value)) { return; }
            $value = preg_replace_callback('~(!\[[^\]\r\n]*\]\()([^\s)]+)(\))~u', $replace, $value);
            $value = preg_replace_callback('~(<img\b[^>]*?\bsrc\s*=\s*["\'])([^"\']+)(["\'])~iu', $replace, $value);
            if ($value === null) { throw new DomainException('문제 내용의 이미지 형식을 확인해 주세요.'); }
        });
        return $texts;
    }
}
