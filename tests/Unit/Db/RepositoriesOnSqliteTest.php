<?php

declare(strict_types=1);

namespace Semitexa\Webhooks\Tests\Unit\Db;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Application\Service\Schema\SqliteSchemaComparator;
use Semitexa\Orm\Application\Service\Sync\SyncEngine;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Webhooks\Application\Db\MySQL\Model\WebhookAttemptResourceModel;
use Semitexa\Webhooks\Application\Db\MySQL\Model\WebhookInboxResourceModel;
use Semitexa\Webhooks\Application\Db\MySQL\Model\WebhookOutboxResourceModel;
use Semitexa\Webhooks\Application\Db\MySQL\Repository\InboundDeliveryRepository;
use Semitexa\Webhooks\Application\Db\MySQL\Repository\OutboundDeliveryRepository;
use Semitexa\Webhooks\Application\Db\MySQL\Repository\WebhookAttemptRepository;

/**
 * The raw SQL of the repositories on SQLite, where only the replay store was ever run
 * ({@see \Semitexa\Webhooks\Tests\Unit\Auth\ReplayStoreOnSqliteTest}): a cleanup with a batch size was a
 * syntax error, and a replay by force found no row. On MySQL the integration tests have both.
 */
final class RepositoriesOnSqliteTest extends TestCase
{
    private OrmManager $orm;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $db = $this->orm->getAdapter();
        $models = $this->createStub(ClassDiscovery::class);
        $models->method('findClassesWithAttribute')->willReturn([WebhookInboxResourceModel::class, WebhookOutboxResourceModel::class, WebhookAttemptResourceModel::class]);
        foreach ((new SyncEngine($db))->buildPlan((new SqliteSchemaComparator($db))->compare((new SchemaCollector($models, 'sqlite'))->collect()))->getOperations() as $made) {
            $db->execute($made->sql);
        }
    }

    /** @return iterable<string, array{class-string, string, array<string, string|int>, array<string, string|int>}> */
    public static function cleaned(): iterable
    {
        yield 'incoming' => [InboundDeliveryRepository::class, 'webhook_inbox', ['status' => 'processed'], ['status' => 'received']];
        yield 'outgoing' => [OutboundDeliveryRepository::class, 'webhook_outbox', ['status' => 'delivered'], ['status' => 'pending']];
        yield 'attempts' => [WebhookAttemptRepository::class, 'webhook_attempts', [], ['created_at' => '2026-12-30 10:00:00']];
    }

    /**
     * @param class-string $repository
     * @param array<string, string|int> $old
     * @param array<string, string|int> $kept
     */
    #[Test]
    #[DataProvider('cleaned')]
    public function a_cleanup_takes_a_batch_and_the_next_one_the_rest(string $repository, string $table, array $old, array $kept): void
    {
        foreach (range(1, 5) as $i) {
            $this->row($table, $old + ['created_at' => '2026-01-01 00:00:0' . $i]);
        }
        $this->row($table, $kept + ['created_at' => '2026-01-01 00:00:00']);
        $clean = fn (?int $limit): int => match ($repository) {
            WebhookAttemptRepository::class => $this->repository($repository)->deleteOlderThan(new \DateTimeImmutable('2026-06-01'), $limit),
            default => $this->repository($repository)->deleteTerminalOlderThan(new \DateTimeImmutable('2026-06-01'), $limit),
        };

        self::assertSame(2, $clean(2));
        self::assertSame(4, $this->rowsIn($table));
        self::assertSame(2, $clean(2));
        self::assertSame(1, $clean(null), 'without a limit all that is left');
        self::assertSame(1, $this->rowsIn($table), 'a row that is not to go stays');
    }

    #[Test]
    public function a_batch_of_one_tenant_leaves_the_others_rows(): void
    {
        foreach (['acme', 'acme', 'other'] as $tenant) {
            $this->row('webhook_inbox', ['status' => 'failed', 'tenant_id' => $tenant, 'created_at' => '2026-01-01 00:00:00']);
            $this->row('webhook_outbox', ['status' => 'failed', 'tenant_id' => $tenant, 'created_at' => '2026-01-01 00:00:00']);
        }
        $before = new \DateTimeImmutable('2026-06-01');

        self::assertSame(2, $this->repository(InboundDeliveryRepository::class)->deleteTerminalOlderThan($before, 10, 'acme'));
        self::assertSame(2, $this->repository(OutboundDeliveryRepository::class)->deleteTerminalOlderThan($before, 10, 'acme'));
        self::assertSame([1, 1], [$this->rowsIn('webhook_inbox'), $this->rowsIn('webhook_outbox')]);
    }

    #[Test]
    public function a_processed_webhook_is_run_again_with_force_alone(): void
    {
        $inbox = $this->repository(InboundDeliveryRepository::class);
        $id = $this->row('webhook_inbox', ['status' => 'processed', 'signature_status' => 'verified', 'processing_started_at' => '2001-01-01 00:00:00']);

        self::assertFalse($inbox->claimForReplay($id, false));
        self::assertTrue($inbox->claimForReplay($id, true));
        self::assertFalse($inbox->claimForReplay($id, true), 'processing since a moment ago, not stuck');

        $stuck = $this->row('webhook_inbox', ['status' => 'processing', 'signature_status' => 'verified', 'processing_started_at' => '2001-01-01 00:00:00']);
        self::assertFalse($inbox->claimForReplay($stuck, false));
        self::assertTrue($inbox->claimForReplay($stuck, true), 'its worker died');

        $refused = $this->row('webhook_inbox', ['status' => 'processed', 'signature_status' => 'rejected']);
        self::assertFalse($inbox->claimForReplay($refused, true), 'force is no signature');
    }

    #[Test]
    public function a_delivered_webhook_is_sent_again_with_force_alone(): void
    {
        $outbox = $this->repository(OutboundDeliveryRepository::class);
        $delivered = $this->row('webhook_outbox', ['status' => 'delivered', 'attempt_count' => 3]);

        self::assertFalse($outbox->resetToPendingUnlessLeased($delivered, false));
        self::assertTrue($outbox->resetToPendingUnlessLeased($delivered, true));
        self::assertSame(['pending', 0], array_values($this->orm->getAdapter()->execute('SELECT status, attempt_count FROM webhook_outbox')->rows[0]));

        $leased = $this->row('webhook_outbox', ['status' => 'delivering', 'lease_owner' => 'w', 'lease_expires_at' => '2999-01-01 00:00:00']);
        self::assertFalse($outbox->resetToPendingUnlessLeased($leased, true), 'a worker is on it');
    }

    private function rowsIn(string $table): int
    {
        return (int) $this->orm->getAdapter()->execute("SELECT COUNT(*) AS n FROM {$table}")->rows[0]['n'];
    }

    /**
     * A row with these values, and something in every other column that must have a value.
     *
     * @param array<string, string|int> $values
     */
    private function row(string $table, array $values): string
    {
        $id = random_bytes(16);
        $row = ['id' => $id] + $values;
        foreach ($this->orm->getAdapter()->execute("SELECT name, type FROM pragma_table_info('{$table}') WHERE \"notnull\" = 1")->rows as $column) {
            $row[$column['name']] ??= match (true) {
                str_contains((string) $column['type'], 'INT') => 1,
                str_contains((string) $column['type'], 'DATE') => '2026-01-01 00:00:00',
                str_contains((string) $column['type'], 'BINARY') => random_bytes(16),
                default => bin2hex(random_bytes(8)),
            };
        }
        $this->orm->getAdapter()->execute(
            "INSERT INTO {$table} (" . implode(', ', array_keys($row)) . ') VALUES (:' . implode(', :', array_keys($row)) . ')',
            $row,
        );

        return $id;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function repository(string $class): object
    {
        $repository = new $class();
        (new \ReflectionProperty($class, 'orm'))->setValue($repository, $this->orm);

        return $repository;
    }
}
