<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

/** Write access used only by the operator's same-site restore. Table/column names are validated identifiers. */
interface ScopedRestoreStore
{
    /** @return array<string,list<string>> table => columns of the current database. */
    public function columns(): array;
    /** @return list<string> primary key columns in order; empty when the table has none. */
    public function primaryKey(string $table): array;
    public function transactional(string $table): bool;
    /** @return list<array<string,mixed>> */
    public function select(string $sql,array $params): array;
    /** INSERT or UPDATE only. Returns affected rows. */
    public function execute(string $sql,array $params): int;
    /** Runs $operation in one transaction; commits only when $commit is true, otherwise always rolls back. */
    public function transaction(\Closure $operation,bool $commit): mixed;
}
