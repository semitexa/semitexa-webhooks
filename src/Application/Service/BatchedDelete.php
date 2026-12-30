<?php

declare(strict_types=1);

namespace Semitexa\Webhooks\Application\Service;

use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Adapter\SqlIdentifier;

/**
 * A DELETE of at most so many rows, in the words of the database it runs on.
 *
 * MySQL has `DELETE … LIMIT`; standard SQL has not, and on SQLite every cleanup with a batch size was
 * a syntax error. There the rows are chosen first, by their ids.
 *
 * @internal
 */
final class BatchedDelete
{
    /**
     * @param string $where the condition, with its placeholders
     * @param int|null $limit rows at most; null or 0: every row the condition finds
     */
    public static function sql(DatabaseAdapterInterface $adapter, string $table, string $where, ?int $limit): string
    {
        $table = SqlIdentifier::quote($table);

        return match (true) {
            $limit === null || $limit < 1 => "DELETE FROM {$table} WHERE {$where}",
            DialectResolver::for($adapter)->name() === 'mysql' => "DELETE FROM {$table} WHERE {$where} LIMIT {$limit}",
            default => "DELETE FROM {$table} WHERE id IN (SELECT id FROM {$table} WHERE {$where} LIMIT {$limit})",
        };
    }
}
