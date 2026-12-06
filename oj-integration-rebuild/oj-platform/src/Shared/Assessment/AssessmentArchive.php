<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Shared\Assessment;

use DomainException;
use JsonException;
use ZipArchive;

/** A single assessment with checksummed private assets. Files are never extracted by name. */
final class AssessmentArchive
{
    private const LIMIT = 32 * 1024 * 1024;
    private const MAX_FILES = 2048;
    private const MANIFEST_LIMIT = 2 * 1024 * 1024;

    public static function write(string $target, string $kind, array $definition, array $files, array $versions = []): void
    {
        self::kind($kind);
        $versions += array_fill_keys(array_keys(AssessmentRequirements::links($kind, $definition)), 1);
        $requires = AssessmentRequirements::records($versions);
        AssessmentRequirements::parse($kind, $requires);
        $json = self::json($definition);
        $entries = ['assessment.json' => $json];
        foreach ($files as $key => $bytes) {
            self::assetKey($key);
            if (!is_string($bytes)) {
                throw new DomainException('첨부파일 본문이 올바르지 않습니다.');
            }
            $entries['assets/'.$key] = $bytes;
        }
        if (count($entries) >= self::MAX_FILES) {
            throw new DomainException('평가 파일 수가 허용 범위를 넘습니다.');
        }
        $size = 0;
        $inventory = [];
        foreach ($entries as $path => $bytes) {
            $size += strlen($bytes);
            $inventory[] = ['path'=>$path, 'bytes'=>strlen($bytes), 'sha256'=>hash('sha256', $bytes)];
        }
        $manifest = self::json(['format'=>'oj-assessment', 'version'=>2, 'root'=>'assessment.json',
            'provider'=>$kind, 'schema'=>1, 'requires'=>$requires, 'files'=>$inventory]);
        if ($size + strlen($manifest) > self::LIMIT || strlen($manifest) > self::MANIFEST_LIMIT) {
            throw new DomainException('평가에 포함된 자료가 파일 크기 한도를 넘습니다.');
        }
        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new DomainException('평가 파일을 만들 수 없습니다.');
        }
        try {
            foreach (['manifest.json'=>$manifest] + $entries as $path => $bytes) {
                if (!$zip->addFromString($path, $bytes)) {
                    throw new DomainException('평가 자료를 파일에 기록할 수 없습니다.');
                }
            }
        } finally {
            if (!$zip->close()) {
                throw new DomainException('평가 파일 저장에 실패했습니다.');
            }
        }
    }

    public static function read(string $source): array
    {
        $zip = new ZipArchive();
        // The archive may contain a small amount of ZIP framing beyond the payload.
        if (!is_file($source) || filesize($source) > self::LIMIT + self::MANIFEST_LIMIT
            || $zip->open($source, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new DomainException('읽을 수 있는 평가 ZIP 파일을 선택해 주세요.');
        }
        try {
            if ($zip->numFiles < 2 || $zip->numFiles > self::MAX_FILES) {
                throw new DomainException('평가 파일 목록을 확인해 주세요.');
            }
            $sizes = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $entry = $zip->statIndex($i);
                $name = $entry['name'] ?? '';
                if ($name !== 'manifest.json' && $name !== 'assessment.json') {
                    if (!str_starts_with($name, 'assets/')) {
                        throw new DomainException('평가에서 허용하지 않는 파일 경로입니다.');
                    }
                    self::assetKey(substr($name, 7));
                }
                $length = $entry['size'] ?? -1;
                if (isset($sizes[$name]) || $length < 0 || ($total += $length) > self::LIMIT
                    || ($entry['encryption_method'] ?? 0) !== 0) {
                    throw new DomainException('파일 목록, 크기 또는 암호화 설정을 확인해 주세요.');
                }
                $sizes[$name] = $length;
            }
            if (!isset($sizes['manifest.json'], $sizes['assessment.json']) || $sizes['manifest.json'] > self::MANIFEST_LIMIT) {
                throw new DomainException('평가 파일의 구성 목록이 올바르지 않습니다.');
            }
            $manifest = self::object(self::bytes($zip, 'manifest.json', $sizes['manifest.json']));
            $kind = self::kind($manifest['provider'] ?? null);
            $version = $manifest['version'] ?? null;
            if (($manifest['format'] ?? null) !== 'oj-assessment' || ($manifest['root'] ?? null) !== 'assessment.json'
                || !(($version === 2 && ($manifest['schema'] ?? null) === 1) || ($version === 1 && $kind === 'oj-essay-interview'))) {
                throw new DomainException('지원되는 평가 파일 버전을 확인해 주세요.');
            }
            unset($sizes['manifest.json']);
            $records = $manifest['files'] ?? null;
            if (!is_array($records) || !array_is_list($records) || count($records) !== count($sizes)) {
                throw new DomainException('필수 자료 목록과 실제 파일 수가 다릅니다.');
            }
            $files = [];
            $definition = null;
            foreach ($records as $record) {
                $path = is_array($record) ? ($record['path'] ?? null) : null;
                if (!is_string($path) || !isset($sizes[$path]) || ($record['bytes'] ?? null) !== $sizes[$path]) {
                    throw new DomainException('자료가 누락되었거나 크기가 다릅니다.');
                }
                $bytes = self::bytes($zip, $path, $sizes[$path]);
                unset($sizes[$path]);
                if (hash('sha256', $bytes) !== ($record['sha256'] ?? null)) {
                    throw new DomainException($path.' 자료가 손상되었습니다.');
                }
                if ($path === 'assessment.json') {
                    $definition = self::object($bytes);
                } else {
                    $files[substr($path, 7)] = $bytes;
                }
            }
            $links = $version === 2 ? AssessmentRequirements::links($kind, $definition) : [$kind=>[]];
            $versions = $version === 2 && array_key_exists('requires', $manifest)
                ? AssessmentRequirements::parse($kind, $manifest['requires']) : array_fill_keys(array_keys($links), 1);
            if (array_diff_key($links, $versions)) { throw new DomainException('연결된 평가 도구가 구성 목록에서 누락되었습니다.'); }
            return ['kind'=>$kind, 'definition'=>$definition, 'files'=>$files, 'version'=>$version, 'requires'=>$versions];
        } finally {
            $zip->close();
        }
    }

    private static function bytes(ZipArchive $zip, string $name, int $length): string
    {
        $bytes = $zip->getFromName($name, $length + 1);
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new DomainException('평가 자료를 끝까지 읽을 수 없습니다.');
        }
        return $bytes;
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function object(string $bytes): array
    {
        try {
            $value = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('평가 정의의 JSON 형식이 올바르지 않습니다.');
        }
        if (!is_array($value) || array_is_list($value)) {
            throw new DomainException('평가 정의에는 이름이 있는 필드가 필요합니다.');
        }
        return $value;
    }

    public static function kind(mixed $key): string
    {
        if (!is_string($key) || !preg_match('/^[a-z][a-z0-9.-]{0,95}$/D', $key)) {
            throw new DomainException('평가 종류가 올바르지 않습니다.');
        }
        return $key;
    }

    private static function assetKey(mixed $key): void
    {
        if (!is_string($key) || strlen($key) > 240
            || !preg_match('~^[a-zA-Z0-9_-][a-zA-Z0-9._-]*(?:/[a-zA-Z0-9_-][a-zA-Z0-9._-]*)*$~D', $key)) {
            throw new DomainException('평가 첨부의 내부 경로가 올바르지 않습니다.');
        }
    }
}
