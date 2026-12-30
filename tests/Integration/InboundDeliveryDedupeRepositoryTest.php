<?php

declare(strict_types=1);

namespace Semitexa\Webhooks\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Webhooks\Tests\Support\RequiresBackingServices;
use Semitexa\Core\Container\ContainerFactory;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Semitexa\Webhooks\Application\Db\MySQL\Repository\InboundDeliveryRepository;
use Semitexa\Webhooks\Application\Service\Inbound\HmacSha256SignatureVerifier;
use Semitexa\Webhooks\Application\Service\Inbound\InboundDedupeKeyFactory;
use Semitexa\Webhooks\Application\Service\Inbound\InboundWebhookReceiver;
use Semitexa\Webhooks\Application\Service\Inbound\InboundWebhookService;
use Semitexa\Webhooks\Domain\Contract\WebhookAttemptRepositoryInterface;
use Semitexa\Webhooks\Domain\Contract\WebhookEndpointDefinitionRepositoryInterface;
use Semitexa\Webhooks\Domain\Contract\WebhookInboundProcessorInterface;
use Semitexa\Webhooks\Domain\Model\InboundDelivery;
use Semitexa\Webhooks\Domain\Model\InboundWebhookEnvelope;
use Semitexa\Webhooks\Domain\Model\WebhookEndpointDefinition;
use Semitexa\Webhooks\Domain\Enum\InboundStatus;
use Semitexa\Webhooks\Domain\Enum\SignatureStatus;
use Semitexa\Webhooks\Domain\Enum\WebhookDirection;

/**
 * Integration test for the inbound delivery dedupe atomic-claim contract.
 * Drives Semitexa\Webhooks\Application\Db\MySQL\Repository\InboundDeliveryRepository
 * against real MySQL.
 *
 * The repository's atomicity rests on two pieces working together: the
 * UNIQUE constraint on webhook_inbox.dedupe_key, and the try-insert +
 * catch-duplicate pattern in insertOrMatchDedupe. A check-then-insert
 * sequence (findByDedupeKey then insert) would be race-prone: two
 * concurrent workers/processes could both observe "not found" and both
 * insert, producing duplicate rows for the same logical event. These
 * tests pin the contract end-to-end against a real MySQL table with the
 * unique constraint applied.
 */
final class InboundDeliveryDedupeRepositoryTest extends TestCase
{
    use RequiresBackingServices;

    private OrmManager $orm;
    private InboundDeliveryRepository $repo;

    protected function setUp(): void
    {
        $this->orm = self::mysqlOrm();
        $container = ContainerFactory::get();

        $this->resetTable();
        $this->repo = $container->get(InboundDeliveryRepository::class);
    }

    protected function tearDown(): void
    {
        if (!isset($this->orm)) {
            return;
        }
        try {
            $this->orm->getAdapter()->execute('DROP TABLE IF EXISTS `webhook_inbox`');
        } catch (\Throwable) {
            // best effort
        }
    }

    private function resetTable(): void
    {
        $adapter = $this->orm->getAdapter();
        $adapter->execute('DROP TABLE IF EXISTS `webhook_inbox`');
        // Schema mirrors WebhookInboxResourceModel exactly. The UNIQUE
        // INDEX on dedupe_key is load-bearing — without it, the ORM-level
        // insert() would silently allow duplicates and the race fix in
        // the repository would have nothing to catch.
        $adapter->execute(<<<'SQL'
CREATE TABLE `webhook_inbox` (
    id BINARY(16) NOT NULL,
    endpoint_definition_id BINARY(16) NOT NULL,
    provider_key VARCHAR(64) NOT NULL,
    endpoint_key VARCHAR(191) NOT NULL,
    tenant_id VARCHAR(64) NULL,
    provider_event_id VARCHAR(255) NULL,
    dedupe_key VARCHAR(255) NOT NULL,
    signature_status VARCHAR(32) NOT NULL,
    status VARCHAR(32) NOT NULL,
    content_type VARCHAR(128) NULL,
    http_method VARCHAR(16) NOT NULL,
    request_uri VARCHAR(2048) NOT NULL,
    headers_json LONGTEXT NULL,
    raw_body LONGTEXT NULL,
    raw_body_sha256 CHAR(64) NOT NULL,
    parsed_event_type VARCHAR(191) NULL,
    first_received_at DATETIME NOT NULL,
    last_received_at DATETIME NOT NULL,
    processing_started_at DATETIME NULL,
    processed_at DATETIME NULL,
    failed_at DATETIME NULL,
    duplicate_count INT NOT NULL,
    last_error LONGTEXT NULL,
    metadata_json LONGTEXT NULL,
    created_at DATETIME NULL,
    updated_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_webhook_inbox_dedupe_key (dedupe_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
    }

    private function makeDelivery(string $dedupeKey, ?string $id = null): InboundDelivery
    {
        $now = new \DateTimeImmutable();
        return new InboundDelivery(
            // BINARY(16) columns: 16 raw bytes, not 32-char hex.
            id: $id !== null ? str_pad(substr($id, 0, 16), 16, "\0") : random_bytes(16),
            endpointDefinitionId: random_bytes(16),
            providerKey: 'dedupe-test',
            endpointKey: 'inbound-dedupe-test',
            tenantId: null,
            providerEventId: 'evt-' . substr($dedupeKey, 0, 16),
            dedupeKey: $dedupeKey,
            signatureStatus: SignatureStatus::Pending,
            status: InboundStatus::Received,
            contentType: 'application/json',
            httpMethod: 'POST',
            requestUri: '/webhooks/inbound-dedupe',
            headers: ['X-Test' => 'inbound-dedupe-integration'],
            rawBody: '{}',
            rawBodySha256: hash('sha256', '{}'),
            parsedEventType: 'inbound-dedupe.test.v1',
            firstReceivedAt: $now,
            lastReceivedAt: $now,
        );
    }

    private function rowCount(string $dedupeKey): int
    {
        return (int) $this->orm->getAdapter()->execute(
            'SELECT COUNT(*) AS c FROM webhook_inbox WHERE dedupe_key = :k',
            ['k' => $dedupeKey],
        )->fetchColumn();
    }

    /**
     * What a processor says is a driver's or a server's message. Refused, the row stayed `processing`:
     * every retry of the sender was its duplicate, and the event was lost.
     */
    #[Test]
    public function a_failure_whose_reason_is_not_utf8_is_recorded_and_its_retry_runs(): void
    {
        $delivery = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-reason'));
        $delivery->markVerified();
        $delivery->markProcessing();
        $this->repo->save($delivery);
        $delivery->markFailed("acc\xe8s refus\xe9");
        $this->repo->save($delivery);

        $retry = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-reason'));

        self::assertSame([InboundStatus::Received, "acc\u{FFFD}s refus\u{FFFD}"], [$retry->getStatus(), $retry->getLastError()]);
    }

    // ------------------------------------------------------------------
    //  What the columns would refuse: other bytes than text, and long texts
    // ------------------------------------------------------------------

    /**
     * An XML in windows-1251, signed right, was answered 500 at every retry and never received. The
     * processor gets the bytes that were signed, when they arrive and when the delivery is run again.
     */
    #[Test]
    public function a_request_that_is_not_utf8_is_received_and_run_again_byte_for_byte(): void
    {
        $body = "<order><shop>\xc7\xe0\xec\xee\xe2</shop></order>\x00\xff";
        $seen = new class implements WebhookInboundProcessorInterface {
            /** @var list<string> */
            public array $bodies = [];

            public function process(InboundWebhookEnvelope $envelope): void
            {
                $this->bodies[] = $envelope->rawBody;
                if (count($this->bodies) === 1) {
                    throw new \RuntimeException('not yet');
                }
            }
        };

        $received = $this->receiver()->receive($this->request($body, self::OTHER_BYTES), $seen);
        self::assertSame([InboundStatus::Failed, 'not yet'], [$received->getStatus(), $received->getLastError()]);
        $kept = $this->repo->findByDedupeKey($received->getDedupeKey());
        self::assertNotNull($kept);
        $this->receiver()->replay($kept, $seen);

        self::assertSame([$body, $body], $seen->bodies);
        self::assertSame(InboundStatus::Processed, $this->repo->findByDedupeKey($received->getDedupeKey())?->getStatus());
    }

    /** Unsigned it is anybody's, and refused as any forged one is: no 500 to fill the log with. Its head is there to be read. */
    #[Test]
    public function an_unsigned_request_that_is_not_utf8_is_refused_like_any_other(): void
    {
        foreach (["<a>\xc7\xe0</a>" => "<a>\u{FFFD}\u{FFFD}</a>", str_repeat('<a>', 2000) . "\xc7" => mb_strcut(str_repeat('<a>', 2000), 0, 4096)] as $body => $head) {
            $refused = $this->receiver()->receive($this->request($body, self::OTHER_BYTES, signature: 'forged'));

            $kept = $this->repo->findByDedupeKey($refused->getDedupeKey());
            self::assertSame([InboundStatus::RejectedSignature, $head], [$kept?->getStatus(), $kept?->getRawBody()]);
        }
    }

    /** What describes the request is cut to its columns, by characters, and says so of a letter nobody can read. */
    #[Test]
    public function a_long_description_does_not_refuse_the_request(): void
    {
        $long = str_repeat('ї', 3000);
        $received = $this->receiver()->receive(new InboundWebhookEnvelope(
            endpointKey: 'partner', httpMethod: $long, requestUri: $long, contentType: $long,
            headers: ['X-Webhook-Event-Id' => $long, 'X-Webhook-Event-Type' => $long] + $this->signed('{}'), rawBody: '{}',
        ));

        $kept = $this->repo->findByDedupeKey($received->getDedupeKey());
        self::assertNotNull($kept);
        self::assertSame(
            [255, 191, 128, 16, 2048],
            array_map(static fn (?string $text): int => mb_strlen((string) $text), [$kept->getProviderEventId(), $kept->getParsedEventType(), $kept->getContentType(), $kept->getHttpMethod(), $kept->getRequestUri()]),
        );

        $odd = $this->receiver()->receive($this->request('{"n":1}', self::OTHER_BYTES));
        $kept = $this->repo->findByDedupeKey($odd->getDedupeKey());
        self::assertSame(
            ["evt \u{FFFD}", "type \u{FFFD}", "text/xml; charset=\u{FFFD}", '/webhooks/partner?q=' . "\u{FFFD}"],
            [$kept?->getProviderEventId(), $kept?->getParsedEventType(), $kept?->getContentType(), $kept?->getRequestUri()],
        );
    }

    private const array OTHER_BYTES = ['X-Webhook-Event-Id' => "evt \xe7", 'X-Webhook-Event-Type' => "type \xe7", 'X-Shop' => "\xc7\xe0"];

    /** @param array<string, string> $headers */
    private function request(string $body, array $headers, ?string $signature = null): InboundWebhookEnvelope
    {
        return new InboundWebhookEnvelope(
            endpointKey: 'partner', httpMethod: 'POST', requestUri: "/webhooks/partner?q=\xe7", contentType: "text/xml; charset=\xe7",
            headers: $headers + $this->signed($body, $signature), rawBody: $body,
        );
    }

    /** @return array<string, string> */
    private function signed(string $body, ?string $signature = null): array
    {
        $at = (string) time();

        return ['X-Webhook-Timestamp' => $at, 'X-Webhook-Signature' => 'sha256=' . ($signature ?? hash_hmac('sha256', $at . '.' . $body, 'partner-secret'))];
    }

    private function receiver(): InboundWebhookReceiver
    {
        $endpoints = $this->createStub(WebhookEndpointDefinitionRepositoryInterface::class);
        $endpoints->method('findByEndpointKey')->willReturn(new WebhookEndpointDefinition(
            id: Uuid7::generate(), endpointKey: 'partner', direction: WebhookDirection::Inbound, providerKey: 'partner',
            enabled: true, tenantId: null, verificationMode: 'hmac-sha256', signingMode: null, secretRef: 'partner-secret',
            targetUrl: null, timeoutSeconds: 5, maxAttempts: 5, initialBackoffSeconds: 30, maxBackoffSeconds: 3600,
            dedupeWindowSeconds: null, handlerClass: null, defaultHeaders: null, metadata: null,
            createdAt: new \DateTimeImmutable(), updatedAt: new \DateTimeImmutable(),
        ));
        $service = new InboundWebhookService();
        (new \ReflectionProperty($service, 'inboundRepo'))->setValue($service, $this->repo);
        (new \ReflectionProperty($service, 'attemptRepo'))->setValue($service, $this->createStub(WebhookAttemptRepositoryInterface::class));
        $receiver = new InboundWebhookReceiver();
        foreach ([
            'endpointRepo' => $endpoints,
            'verifier' => new HmacSha256SignatureVerifier(),
            'inboxRepo' => $this->repo,
            'inboundService' => $service,
            'dedupeKeyFactory' => new InboundDedupeKeyFactory(),
        ] as $property => $value) {
            (new \ReflectionProperty($receiver, $property))->setValue($receiver, $value);
        }

        return $receiver;
    }

    // ------------------------------------------------------------------
    //  Sequential atomic-claim contract
    // ------------------------------------------------------------------

    #[Test]
    public function first_insertOrMatchDedupe_creates_a_new_row(): void
    {
        $delivery = $this->makeDelivery('dedupe-test-first');
        $result = $this->repo->insertOrMatchDedupe($delivery);

        self::assertNotSame(InboundStatus::DuplicateIgnored, $result->getStatus(), 'first call must NOT report duplicate');
        self::assertSame(0, $result->getDuplicateCount());
        self::assertSame(1, $this->rowCount('dedupe-test-first'));
    }

    #[Test]
    public function second_insertOrMatchDedupe_for_same_key_returns_matched_existing_and_does_not_insert(): void
    {
        $first  = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-replay'));
        $second = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-replay'));

        self::assertNotSame(InboundStatus::DuplicateIgnored, $first->getStatus(), 'first call must NOT report duplicate');
        self::assertSame(InboundStatus::DuplicateIgnored, $second->getStatus(), 'second call must report DuplicateIgnored');
        self::assertGreaterThanOrEqual(1, $second->getDuplicateCount());
        // The row-count assertion is the load-bearing proof of atomicity.
        // The id comparison is fragile because BINARY(16) ↔ UUID-string
        // formatting differs between the just-inserted in-memory object and
        // the DB-roundtripped object — both refer to the same logical row,
        // but they don't compare-equal as strings.
        self::assertSame(1, $this->rowCount('dedupe-test-replay'), 'exactly one row must exist for the dedupe key');
    }

    #[Test]
    public function a_repeat_keeps_the_status_the_row_earned(): void
    {
        $first = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-processed'));
        $first->markProcessed();
        $this->repo->save($first);

        $repeat = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-processed'));

        self::assertSame(InboundStatus::DuplicateIgnored, $repeat->getStatus(), 'the caller is told it was a duplicate');
        self::assertSame(InboundStatus::Processed, $this->repo->findByDedupeKey('dedupe-test-processed')?->getStatus(), 'the row was overwritten to duplicate_ignored');
        self::assertSame(1, $this->repo->findByDedupeKey('dedupe-test-processed')?->getDuplicateCount());
    }

    #[Test]
    public function a_repeat_of_a_failed_delivery_is_handed_back_to_be_processed_again(): void
    {
        $first = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-failed'));
        $first->markFailed('handler crashed');
        $this->repo->save($first);

        $retry = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-failed'));
        $sameMoment = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-failed'));

        self::assertSame(InboundStatus::Received, $retry->getStatus(), 'a provider retry of a failure was ignored as a duplicate');
        self::assertSame(1, $retry->getDuplicateCount(), 'read back after the claim, so the saves that follow keep the counter');
        self::assertSame(InboundStatus::DuplicateIgnored, $sameMoment->getStatus(), 'claimed once: a second retry does not process it again');
        self::assertSame(1, $this->rowCount('dedupe-test-failed'));
    }

    /** The request that stored it died before processing: every retry was ignored as its duplicate. */
    #[Test]
    public function a_row_abandoned_before_processing_is_handed_to_the_next_retry(): void
    {
        $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-abandoned'));
        $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-fresh'));
        $this->orm->getAdapter()->execute(
            "UPDATE webhook_inbox SET updated_at = '2001-01-01 00:00:00' WHERE dedupe_key = 'dedupe-test-abandoned'",
        );

        self::assertSame(InboundStatus::Received, $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-abandoned'))->getStatus());
        self::assertSame(InboundStatus::DuplicateIgnored, $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-abandoned'))->getStatus(), 'claimed once');
        self::assertSame(InboundStatus::DuplicateIgnored, $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-fresh'))->getStatus(), 'a request may still be on a fresh one');
    }

    /** Received without a processor, a delivery rests in verified: a later repeat is a duplicate, not new work. */
    #[Test]
    public function an_old_verified_row_is_a_duplicate_not_abandoned(): void
    {
        $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-resting'));
        $this->orm->getAdapter()->execute(
            "UPDATE webhook_inbox SET status = 'verified', updated_at = '2001-01-01 00:00:00' WHERE dedupe_key = 'dedupe-test-resting'",
        );

        self::assertSame(InboundStatus::DuplicateIgnored, $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-resting'))->getStatus());
    }

    #[Test]
    public function two_replays_at_once_cannot_both_take_a_delivery(): void
    {
        $row = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-replay'));
        $this->orm->getAdapter()->execute("UPDATE webhook_inbox SET signature_status = 'verified', status = 'failed' WHERE dedupe_key = 'dedupe-test-replay'");

        self::assertTrue($this->repo->claimForReplay($row->getId(), false));
        self::assertFalse($this->repo->claimForReplay($row->getId(), false), 'processing now');
        self::assertFalse($this->repo->claimForReplay($row->getId(), true), 'and not stuck: it started a moment ago');
    }

    /**
     * A processed row keeps the processing_started_at of its first run, hours
     * old: a second forced replay, before the first one's own save, read the
     * row it had just lost as stuck and ran the processor again.
     */
    #[Test]
    public function a_forced_replay_of_a_row_processed_long_ago_is_taken_once(): void
    {
        $row = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-forced'));
        $this->orm->getAdapter()->execute("UPDATE webhook_inbox SET signature_status = 'verified', status = 'processed', processing_started_at = '2001-01-01 00:00:00' WHERE dedupe_key = 'dedupe-test-forced'");

        self::assertTrue($this->repo->claimForReplay($row->getId(), true));
        // The second replay a second later. In the same second its UPDATE
        // would change nothing, and MySQL reports no row: refused by luck.
        $this->orm->getAdapter()->execute("UPDATE webhook_inbox SET updated_at = '2001-01-01 00:00:01' WHERE dedupe_key = 'dedupe-test-forced'");
        self::assertFalse($this->repo->claimForReplay($row->getId(), true), 'processing since a moment ago, not stuck');
    }

    #[Test]
    public function force_takes_a_row_whose_worker_died_and_none_whose_signature_was_refused(): void
    {
        $row = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-stuck'));
        $set = fn (string $signature, string $status): mixed => $this->orm->getAdapter()->execute("UPDATE webhook_inbox SET signature_status = '{$signature}', status = '{$status}', processing_started_at = '2001-01-01 00:00:00' WHERE dedupe_key = 'dedupe-test-stuck'");

        $set('verified', 'processing');
        self::assertFalse($this->repo->claimForReplay($row->getId(), false));
        self::assertTrue($this->repo->claimForReplay($row->getId(), true));

        $set('rejected', 'processed');
        self::assertFalse($this->repo->claimForReplay($row->getId(), true), 'force is no signature');
    }

    /** A replay taking a row a provider retry was moving on ran the processor twice. */
    #[Test]
    public function a_replay_takes_a_waiting_row_only_once_it_has_been_still(): void
    {
        $row = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-waiting'));
        $this->orm->getAdapter()->execute("UPDATE webhook_inbox SET signature_status = 'verified', status = 'verified' WHERE dedupe_key = 'dedupe-test-waiting'");

        self::assertFalse($this->repo->claimForReplay($row->getId(), false));

        $this->orm->getAdapter()->execute("UPDATE webhook_inbox SET updated_at = '2001-01-01 00:00:00' WHERE dedupe_key = 'dedupe-test-waiting'");
        self::assertTrue($this->repo->claimForReplay($row->getId(), false));
    }

    #[Test]
    public function different_dedupe_keys_create_independent_rows(): void
    {
        $a = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-alpha'));
        $b = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-beta'));

        self::assertNotSame($a->getId(), $b->getId());
        self::assertSame(1, $this->rowCount('dedupe-test-alpha'));
        self::assertSame(1, $this->rowCount('dedupe-test-beta'));
    }

    // ------------------------------------------------------------------
    //  Cross-instance simulation (multi-worker safety)
    // ------------------------------------------------------------------

    #[Test]
    public function two_separate_repository_instances_share_the_database(): void
    {
        // Simulates two PHP workers each holding their own InboundDeliveryRepository
        // wrapping the same OrmManager (same DB). Atomicity comes from the DB
        // unique constraint, not from sharing PHP state.
        $container = ContainerFactory::get();
        $repoA = $container->get(InboundDeliveryRepository::class);
        $repoB = clone $repoA;

        $a = $repoA->insertOrMatchDedupe($this->makeDelivery('dedupe-test-cross'));
        $b = $repoB->insertOrMatchDedupe($this->makeDelivery('dedupe-test-cross'));

        self::assertNotSame(InboundStatus::DuplicateIgnored, $a->getStatus());
        self::assertSame(InboundStatus::DuplicateIgnored, $b->getStatus());
        self::assertSame(1, $this->rowCount('dedupe-test-cross'), 'cross-instance INSERT race must produce exactly one row');
    }

    // ------------------------------------------------------------------
    //  Error handling — duplicate ≠ fatal, real DB errors must surface
    // ------------------------------------------------------------------

    #[Test]
    public function duplicate_key_conflict_is_handled_as_match_not_thrown(): void
    {
        $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-no-throw'));
        $threw = false;
        try {
            $second = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-no-throw'));
            self::assertSame(InboundStatus::DuplicateIgnored, $second->getStatus());
        } catch (\Throwable) {
            $threw = true;
        }
        self::assertFalse($threw, 'duplicate key must not throw');
    }

    #[Test]
    public function real_db_error_is_not_swallowed_as_duplicate(): void
    {
        // Drop the table to provoke a "table does not exist" error. Only
        // an ACTUAL unique-constraint violation maps to a match — every
        // other DB error must surface to the caller so broken infrastructure
        // never silently appears as "every webhook duplicated".
        $this->orm->getAdapter()->execute('DROP TABLE webhook_inbox');

        $this->expectException(\Throwable::class);
        try {
            $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-table-gone'));
        } finally {
            // Re-create table so tearDown's DROP IF EXISTS doesn't itself fail.
            $this->resetTable();
        }
    }

    // ------------------------------------------------------------------
    //  Persistence / repository-recreation survival
    // ------------------------------------------------------------------

    #[Test]
    public function dedupe_survives_repository_recreation(): void
    {
        $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-persist'));

        // Build a fresh repository instance — same DB, no shared PHP state.
        $freshRepo = clone $this->repo;

        $second = $freshRepo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-persist'));
        self::assertSame(InboundStatus::DuplicateIgnored, $second->getStatus());
        self::assertSame(1, $this->rowCount('dedupe-test-persist'));
    }

    // ------------------------------------------------------------------
    //  Burst — many concurrent-shape sequential dispatches
    // ------------------------------------------------------------------

    #[Test]
    public function burst_of_30_attempts_for_one_dedupe_key_creates_exactly_one_row(): void
    {
        // Sequential burst — every attempt uses the same dedupe key. After
        // the burst, exactly one row exists; every second-or-later call
        // matched the first. This is the user-visible side-effect-once
        // contract for inbound webhook ingestion.
        for ($i = 0; $i < 30; $i++) {
            $result = $this->repo->insertOrMatchDedupe($this->makeDelivery('dedupe-test-burst'));
            if ($i > 0) {
                self::assertSame(
                    InboundStatus::DuplicateIgnored,
                    $result->getStatus(),
                    "attempt {$i} must report DuplicateIgnored",
                );
            }
        }
        self::assertSame(1, $this->rowCount('dedupe-test-burst'));
    }
}
