<?php

declare(strict_types=1);

namespace Semitexa\Webhooks\Application\Db\MySQL\Repository;

use Semitexa\Orm\Exception\LockWaitTimeoutException;
use Semitexa\Orm\Exception\DeadlockException;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesRepositoryContract;
use Semitexa\Core\Support\Str;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\Direction;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Repository\DomainRepository;
use Semitexa\Webhooks\Application\Db\MySQL\Model\WebhookOutboxResourceModel;
use Semitexa\Webhooks\Application\Service\BatchedDelete;
use Semitexa\Webhooks\Domain\Contract\OutboundDeliveryRepositoryInterface;
use Semitexa\Webhooks\Domain\Model\OutboundDelivery;
use Semitexa\Webhooks\Domain\Enum\OutboundStatus;

#[SatisfiesRepositoryContract(of: OutboundDeliveryRepositoryInterface::class)]
final class OutboundDeliveryRepository implements OutboundDeliveryRepositoryInterface
{
    /** MySQL's error code for a duplicate entry on a unique or primary key. */
    private const MYSQL_DUPLICATE_ENTRY = 1062;

    #[InjectAsReadonly]
    protected OrmManager $orm;

    private ?DomainRepository $repository = null;

    public function findById(string $id): ?OutboundDelivery
    {
        /** @var OutboundDelivery|null */
        return $this->repository()->findById($id);
    }

    public function save(object $entity): void
    {
        if (!$entity instanceof OutboundDelivery) {
            throw new \InvalidArgumentException(sprintf('Expected %s, got %s.', OutboundDelivery::class, $entity::class));
        }

        try {
            $this->repository()->insert($entity);
            return;
        } catch (\Throwable $e) {
            if (!$this->isDuplicateKeyException($e)) {
                throw $e;
            }
        }

        $this->repository()->update($entity);
    }

    public function insertOrMatchIdempotency(OutboundDelivery $delivery): OutboundDelivery
    {
        // Optional-idempotency policy: NULL keys never collide because MySQL
        // UNIQUE indexes treat NULLs as distinct. Skip the dedupe round-trip
        // and just insert.
        if ($delivery->getIdempotencyKey() === null) {
            $this->repository()->insert($delivery);
            return $delivery;
        }

        try {
            /** @var OutboundDelivery */
            return $this->repository()->insert($delivery);
        } catch (\Throwable $e) {
            if (!$this->isDuplicateKeyException($e)) {
                throw $e;
            }
        }

        $existing = $this->findByEndpointAndIdempotencyKey(
            $delivery->getEndpointDefinitionId(),
            (string) $delivery->getIdempotencyKey(),
        );
        if ($existing === null) {
            // INSERT failed with a unique-constraint violation but the
            // matching row vanished before we could read it (cleanup, manual
            // delete). The contract cannot be honored — surface the failure
            // rather than silently swallow.
            throw new \RuntimeException(sprintf(
                'Outbound publisher race: INSERT failed with duplicate key but no row found for (endpoint=%s, idempotencyKey=%s)',
                bin2hex($delivery->getEndpointDefinitionId()),
                (string) $delivery->getIdempotencyKey(),
            ));
        }
        return $existing;
    }

    private function findByEndpointAndIdempotencyKey(string $endpointDefinitionId, string $idempotencyKey): ?OutboundDelivery
    {
        /** @var OutboundDelivery|null */
        return $this->repository()->query()
            ->where(WebhookOutboxResourceModel::column('endpointDefinitionId'), Operator::Equals, $this->normalizeId($endpointDefinitionId))
            ->where(WebhookOutboxResourceModel::column('idempotencyKey'), Operator::Equals, $idempotencyKey)
            ->fetchOneAs(OutboundDelivery::class, $this->orm()->getMapperRegistry());
    }

    public function claimAndLease(string $workerId, \DateTimeImmutable $leaseExpiresAt, int $limit = 1): ?OutboundDelivery
    {
        // The database's clock, not this worker's: a worker whose clock ran
        // ahead took over leases others still held, and sent twice. The lease
        // keeps the length the caller asked for.
        $now = $this->sqlNow();
        $leaseUntil = $this->sqlNow((int) round((float) $leaseExpiresAt->format('U.u') - microtime(true)));

        // A send that killed its worker every time came back as an expired
        // lease and was claimed again, whatever attempt_count said, for good.
        // Out of attempts, it is failed instead.
        // Best effort: a deadlock or lock wait here must not end the worker,
        // the next poll sweeps again.
        try {
            $swept = $this->adapter()->execute(
                "UPDATE webhook_outbox
                 SET status = :failed, lease_owner = NULL, lease_expires_at = NULL,
                     last_error = 'The worker stopped during every attempt: attempts exhausted.'
                 WHERE status = :delivering AND lease_expires_at IS NOT NULL AND lease_expires_at < {$now}
                   AND attempt_count >= max_attempts",
                [
                    'failed' => OutboundStatus::Failed->value,
                    'delivering' => OutboundStatus::Delivering->value,
                ],
            )->rowCount;
            if ($swept > 0) {
                StaticLoggerBridge::warning('webhooks', 'Outbound deliveries failed: their worker stopped during every attempt.', ['count' => $swept]);
            }
        } catch (DeadlockException|LockWaitTimeoutException $e) {
            // Exhausted deliveries stay delivering until a later sweep wins;
            // the candidate select below passes them over meanwhile.
            StaticLoggerBridge::warning('webhooks', 'Outbound exhausted-delivery sweep skipped: those deliveries stay delivering until a later poll sweeps them.', ['error' => $e->getMessage()]);
        }

        // The candidate select only narrows the row set for the conditional
        // UPDATE — it never decides ownership on its own. Ownership is
        // decided by the UPDATE's WHERE clause, which re-checks the
        // claim conditions atomically.
        $candidateIds = $this->selectClaimCandidateIds($now, $limit);
        if ($candidateIds === []) {
            return null;
        }

        // We attempt one candidate at a time so the UPDATE's affected-row
        // count (0 or 1) cleanly indicates whether THIS worker won the
        // claim. Multi-row UPDATE would silently claim N rows but only
        // return one to the caller — those extra claims would sit
        // unprocessed under our worker's lease until it expired.
        foreach ($candidateIds as $candidateId) {
            $result = $this->adapter()->execute(
                "UPDATE webhook_outbox
                 SET lease_owner = :worker_id,
                     lease_expires_at = {$leaseUntil},
                     status = :status_set,
                     attempt_count = attempt_count + 1,
                     last_attempt_at = {$now}
                 WHERE id = :id
                   AND (
                       (status IN (:pending, :retry_scheduled)
                        AND next_attempt_at <= {$now}
                        AND (lease_expires_at IS NULL OR lease_expires_at < {$now}))
                     OR
                       (status = :delivering_check
                        AND lease_expires_at IS NOT NULL
                        AND lease_expires_at < {$now}
                        AND attempt_count < max_attempts)
                   )",
                [
                    'worker_id' => $workerId,
                    'status_set' => OutboundStatus::Delivering->value,
                    'pending' => OutboundStatus::Pending->value,
                    'retry_scheduled' => OutboundStatus::RetryScheduled->value,
                    'delivering_check' => OutboundStatus::Delivering->value,
                    'id' => $candidateId,
                ],
            );

            if ($result->rowCount === 0) {
                // Another worker claimed this row between SELECT and UPDATE.
                // Try the next candidate.
                continue;
            }

            /** @var OutboundDelivery|null $claimed */
            $claimed = $this->repository()->query()
                ->where(WebhookOutboxResourceModel::column('id'), Operator::Equals, $candidateId)
                ->where(WebhookOutboxResourceModel::column('leaseOwner'), Operator::Equals, $workerId)
                ->fetchOneAs(OutboundDelivery::class, $this->orm()->getMapperRegistry());

            if ($claimed !== null) {
                return $claimed;
            }
            // Vanishingly rare: row was re-claimed AND finalized by another
            // worker between our UPDATE and SELECT. Try the next candidate.
        }

        return null;
    }

    public function resetToPendingUnlessLeased(string $deliveryId, bool $allowDelivered): bool
    {
        $now = $this->sqlNow();

        // One statement: checked first and saved after, the reset could land
        // on a row a worker had just claimed, strip its lease, and the next
        // worker sent it a second time. What a forced replay leaves out is
        // decided here, not by `:force = 1`: SQLite is given a value as text,
        // which is no number to it, and a delivered row was never sent again.
        return $this->adapter()->execute(
            "UPDATE webhook_outbox
             SET status = :pending, next_attempt_at = {$now}, attempt_count = 0,
                 lease_owner = NULL, lease_expires_at = NULL, last_error = NULL
             WHERE id = :id
               AND NOT (status = :delivering AND lease_expires_at IS NOT NULL AND lease_expires_at > {$now})
               " . ($allowDelivered ? '' : 'AND status <> :delivered'),
            [
                'pending' => OutboundStatus::Pending->value,
                'delivering' => OutboundStatus::Delivering->value,
                'id' => $this->normalizeId($deliveryId),
                ...($allowDelivered ? [] : ['delivered' => OutboundStatus::Delivered->value]),
            ],
        )->rowCount > 0
            // MySQL counts changed rows: a row already pending, due and with
            // no lease (a second replay within the same second) changed
            // nothing, and is reset all the same.
            || (($row = $this->findById($deliveryId)) !== null && $row->getStatus() === OutboundStatus::Pending && $row->getLeaseOwner() === null);
    }

    public function markDeliveredIfOwned(
        string $deliveryId,
        string $workerId,
        int $httpStatus,
        ?string $responseHeadersJson,
        ?string $responseBody,
    ): bool {
        $result = $this->adapter()->execute(
            'UPDATE webhook_outbox
             SET status = :delivered,
                 delivered_at = :now,
                 last_response_status = :http_status,
                 last_response_headers_json = :headers,
                 last_response_body = :body,
                 last_error = NULL,
                 lease_owner = NULL,
                 lease_expires_at = NULL
             WHERE id = :id
               AND status = :delivering
               AND lease_owner = :worker_id',
            [
                'delivered' => OutboundStatus::Delivered->value,
                'delivering' => OutboundStatus::Delivering->value,
                'now' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.u'),
                'http_status' => $httpStatus,
                'headers' => self::text($responseHeadersJson),
                'body' => self::text($responseBody),
                'id' => $this->normalizeId($deliveryId),
                'worker_id' => $workerId,
            ],
        );
        return $result->rowCount > 0;
    }

    public function markRetryScheduledIfOwned(
        string $deliveryId,
        string $workerId,
        \DateTimeImmutable $nextAttemptAt,
        ?string $error,
    ): bool {
        $result = $this->adapter()->execute(
            'UPDATE webhook_outbox
             SET status = :retry_scheduled,
                 next_attempt_at = :next_attempt_at,
                 last_error = :error,
                 lease_owner = NULL,
                 lease_expires_at = NULL
             WHERE id = :id
               AND status = :delivering
               AND lease_owner = :worker_id',
            [
                'retry_scheduled' => OutboundStatus::RetryScheduled->value,
                'delivering' => OutboundStatus::Delivering->value,
                'next_attempt_at' => $nextAttemptAt->format('Y-m-d H:i:s.u'),
                'error' => self::text($error),
                'id' => $this->normalizeId($deliveryId),
                'worker_id' => $workerId,
            ],
        );
        return $result->rowCount > 0;
    }

    public function markFailedIfOwned(
        string $deliveryId,
        string $workerId,
        ?int $httpStatus,
        ?string $responseBody,
        ?string $error,
    ): bool {
        $result = $this->adapter()->execute(
            'UPDATE webhook_outbox
             SET status = :failed,
                 last_response_status = :http_status,
                 last_response_body = :body,
                 last_error = :error,
                 lease_owner = NULL,
                 lease_expires_at = NULL
             WHERE id = :id
               AND status = :delivering
               AND lease_owner = :worker_id',
            [
                'failed' => OutboundStatus::Failed->value,
                'delivering' => OutboundStatus::Delivering->value,
                'http_status' => $httpStatus,
                'body' => self::text($responseBody),
                'error' => self::text($error),
                'id' => $this->normalizeId($deliveryId),
                'worker_id' => $workerId,
            ],
        );
        return $result->rowCount > 0;
    }

    /**
     * What the receiver or a driver said, as a text column takes it. Refused over one byte, the
     * outcome went unrecorded, the worker stopped, and a delivery that had arrived was sent again
     * when its lease ran out.
     */
    private static function text(?string $theirs): ?string
    {
        return $theirs === null ? null : Str::utf8($theirs);
    }

    /**
     * Convert a UUID-formatted id (the form the ORM hydrator returns from
     * BINARY(16) columns) into the raw 16-byte form that PDO must bind to
     * compare against the column. Pass-through for ids that are already
     * raw bytes.
     */
    private function normalizeId(string $id): string
    {
        if (strlen($id) === 36 && str_contains($id, '-')) {
            return Uuid7::toBytes($id);
        }
        return $id;
    }

    public function findByStatus(string $status, int $limit = 50): array
    {
        /** @var list<OutboundDelivery> */
        return $this->repository()->query()
            ->where(WebhookOutboxResourceModel::column('status'), Operator::Equals, $status)
            ->orderBy(WebhookOutboxResourceModel::column('nextAttemptAt'), Direction::Asc)
            ->limit($limit)
            ->fetchAllAs(OutboundDelivery::class, $this->orm()->getMapperRegistry());
    }

    public function deleteTerminalOlderThan(\DateTimeImmutable $cutoff, ?int $limit = null, ?string $tenantId = null): int
    {
        $where = 'created_at < :cutoff
                  AND status IN (:delivered, :failed, :cancelled)
                  AND (lease_expires_at IS NULL OR lease_expires_at <= ' . $this->sqlNow() . ')';
        $params = [
            'cutoff'    => $cutoff->format('Y-m-d H:i:s.u'),
            'delivered' => OutboundStatus::Delivered->value,
            'failed'    => OutboundStatus::Failed->value,
            'cancelled' => OutboundStatus::Cancelled->value,
        ];

        if ($tenantId !== null) {
            $where .= ' AND tenant_id = :tenant_id';
            $params['tenant_id'] = $tenantId;
        }
        $adapter = $this->adapter();

        return $adapter->execute(BatchedDelete::sql($adapter, 'webhook_outbox', $where, $limit), $params)->rowCount;
    }

    public function countTerminalOlderThan(\DateTimeImmutable $cutoff, ?string $tenantId = null): int
    {
        $sql = 'SELECT COUNT(*) AS c FROM webhook_outbox
             WHERE created_at < :cutoff
               AND status IN (:delivered, :failed, :cancelled)
               AND (lease_expires_at IS NULL OR lease_expires_at <= ' . $this->sqlNow() . ')';
        $params = [
            'cutoff'    => $cutoff->format('Y-m-d H:i:s.u'),
            'delivered' => OutboundStatus::Delivered->value,
            'failed'    => OutboundStatus::Failed->value,
            'cancelled' => OutboundStatus::Cancelled->value,
        ];

        if ($tenantId !== null) {
            $sql .= ' AND tenant_id = :tenant_id';
            $params['tenant_id'] = $tenantId;
        }

        $row = $this->adapter()->execute($sql, $params)->fetchOne();

        return (int) ($row['c'] ?? 0);
    }

    private function repository(): DomainRepository
    {
        return $this->repository ??= $this->orm()->repository(
            WebhookOutboxResourceModel::class,
            OutboundDelivery::class,
        );
    }

    private function orm(): OrmManager
    {
        if (!isset($this->orm)) {
            throw new \LogicException('OutboundDeliveryRepository requires OrmManager injection.');
        }

        return $this->orm;
    }

    /**
     * "Now" (plus $seconds), as SQL the database evaluates. UTC both ways:
     * MySQL sessions are pinned to +00:00 (MySqlSessionTimeZone) and SQLite's
     * 'now' is UTC; the SQLite form pads to the six digits PHP writes.
     */
    private function sqlNow(int $seconds = 0): string
    {
        if ($this->orm()->getDriver() === 'sqlite') {
            return $seconds === 0
                ? "strftime('%Y-%m-%d %H:%M:%f000', 'now')"
                : sprintf("strftime('%%Y-%%m-%%d %%H:%%M:%%f000', 'now', '%+d seconds')", $seconds);
        }

        return $seconds === 0 ? 'NOW(6)' : sprintf('(NOW(6) + INTERVAL %d SECOND)', $seconds);
    }

    /** The caller's transaction when there is one, as the repository's own reads and inserts: a reset on a connection of its own stayed when the caller rolled back. */
    private function adapter(): \Semitexa\Orm\Adapter\DatabaseAdapterInterface
    {
        return $this->orm()->getQueryAdapter();
    }

    /**
     * @param string $now "now" as SQL ({@see sqlNow()})
     * @return list<string>
     */
    private function selectClaimCandidateIds(string $now, int $limit): array
    {
        // Two candidate sources:
        //  1) Pending or RetryScheduled rows whose nextAttemptAt has arrived
        //     and which carry no active lease.
        //  2) Delivering rows whose lease has expired — the previous owner is
        //     either dead, hung, or partitioned. Reclaiming such a row is
        //     part of the retry contract; the conditional UPDATE in
        //     claimAndLease() only commits if the row is still in either
        //     of these states by the time the UPDATE executes. Not one out
        //     of attempts: the UPDATE refuses it, and as the oldest due row
        //     it took the poll's only slot while due rows behind it waited.
        $rows = $this->adapter()->execute(
            "SELECT id
             FROM webhook_outbox
             WHERE (
                 (status IN (:pending, :retry_scheduled)
                  AND next_attempt_at <= {$now}
                  AND (lease_expires_at IS NULL OR lease_expires_at < {$now}))
               OR
                 (status = :delivering
                  AND lease_expires_at IS NOT NULL
                  AND lease_expires_at < {$now}
                  AND attempt_count < max_attempts)
             )
             ORDER BY next_attempt_at ASC
             LIMIT :limit",
            [
                'pending' => OutboundStatus::Pending->value,
                'retry_scheduled' => OutboundStatus::RetryScheduled->value,
                'delivering' => OutboundStatus::Delivering->value,
                'limit' => max(1, $limit),
            ],
        )->fetchAll();

        return array_values(array_filter(array_map(
            static fn(array $row): ?string => isset($row['id']) ? (string) $row['id'] : null,
            $rows,
        )));
    }

    /**
     * A unique/primary-key collision specifically — NOT any integrity
     * violation. SQLSTATE 23000 also covers foreign-key failures (MySQL 1451
     * and 1452), and treating one of those as "someone else won the race"
     * would swallow a real schema failure, so the driver error code decides:
     * MySQL reports 1062 for a duplicate entry.
     *
     * The exception may arrive in several shapes — the ORM's typed
     * ConstraintViolationException (which carries sqlState/driverCode and
     * chains the PDOException), a raw PDOException, or either of them wrapped
     * by a generic rethrow — so the chain is walked rather than the outermost
     * checked.
     */
    private function isDuplicateKeyException(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            // The typed ORM exception, when running against an ORM version
            // that classifies. instanceof against a class the installed ORM
            // does not define is simply false — no error, no autoload.
            if ($current instanceof \Semitexa\Orm\Exception\ConstraintViolationException
                && $current->driverCode === self::MYSQL_DUPLICATE_ENTRY) {
                return true;
            }

            if ($current instanceof \PDOException
                && ($current->errorInfo[1] ?? null) === self::MYSQL_DUPLICATE_ENTRY) {
                return true;
            }

            // Message fallback for drivers that carry no usable code: MySQL
            // says "Duplicate entry", PostgreSQL "duplicate key value",
            // SQLite "UNIQUE constraint failed". Foreign-key failures say
            // "foreign key constraint fails" and match none of these, which
            // is the distinction that matters here.
            $message = strtolower($current->getMessage());
            if (str_contains($message, 'duplicate')
                || str_contains($message, 'unique constraint failed')) {
                return true;
            }
        }

        return false;
    }
}
