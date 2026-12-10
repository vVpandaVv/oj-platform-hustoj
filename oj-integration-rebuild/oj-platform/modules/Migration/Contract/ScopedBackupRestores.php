<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Contract;

/** Site operator restore of an encrypted .ojbackup made on this same installation. */
interface ScopedBackupRestores
{
    public function restoreAllowed(int $actor): bool;
    /** Largest upload piece this server accepts in one request. */
    public function restoreChunkBytes(): int;
    /**
     * Appends one uploaded piece. $uploadId '' starts a new upload.
     * @return array{uploadId:string,received:int,total:int,complete:bool}
     */
    public function receiveRestoreUpload(int $actor,string $uploadId,int $offset,int $total,string $piecePath): array;
    /** Dry run inside a rolled-back transaction. @return array{uploadId:string,token:string,expires:int,summary:array} */
    public function previewRestore(int $actor,string $uploadId): array;
    /** @return array{summary:array} */
    public function applyRestore(int $actor,string $uploadId,string $token): array;
    public function discardRestore(int $actor,string $uploadId): void;
}
