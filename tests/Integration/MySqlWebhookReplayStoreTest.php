<?php

declare(strict_types=1);

namespace Semitexa\Webhooks\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Webhooks\Tests\Support\RequiresBackingServices;
use Semitexa\Webhooks\Tests\Support\RollsBackAPooledTransaction;
use Semitexa\Orm\OrmManager;
use Semitexa\Webhooks\Auth\MySqlWebhookReplayStore;

/**
 * Integration test for the production MySQL-backed replay store.
 *
 * Uses real MySQL from the docker-compose test stack (DB_HOST=mysql,
 * DB_DATABASE=semitexa_test). Each test creates its own clean
 * webhook_replay_keys table via DROP+CREATE in setUp, so a leaked table
 * from a previous run never poisons the next run.
 *
 * The atomic-claim contract is tested end-to-end against the real
 * database — the unique-key constraint and the skipped insert's row count
 * are MySQL guarantees, not framework code, so verifying them
 * against the real engine is the only honest proof.
 */
final class MySqlWebhookReplayStoreTest extends TestCase
{
    use RequiresBackingServices;
    use RollsBackAPooledTransaction;

    private OrmManager $orm;
    private MySqlWebhookReplayStore $store;

    protected function setUp(): void
    {
        $this->orm = self::mysqlOrm();

        $this->resetTable();
        $this->store = new MySqlWebhookReplayStore($this->orm);
    }

    protected function tearDown(): void
    {
        if (!isset($this->orm)) {
            return;
        }
        try {
            // Emptied, not dropped: the store is the default binding now, and a
            // later test in the run that gets it from the container needs its table.
            $this->orm->getAdapter()->execute(
                sprintf('DELETE FROM `%s`', MySqlWebhookReplayStore::TABLE),
            );
        } catch (\Throwable) {
            // best effort
        }
    }

    private function resetTable(): void
    {
        $adapter = $this->orm->getAdapter();
        $adapter->execute(sprintf('DROP TABLE IF EXISTS `%s`', MySqlWebhookReplayStore::TABLE));
        $adapter->execute(sprintf(
            'CREATE TABLE `%s` (
                replay_key VARCHAR(191) NOT NULL,
                first_seen_at DATETIME NOT NULL,
                expires_at DATETIME NULL,
                owner VARCHAR(64) NULL,
                PRIMARY KEY (replay_key),
                INDEX idx_expires_at (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            MySqlWebhookReplayStore::TABLE,
        ));
    }

    // ------------------------------------------------------------------
    //  Atomic claim — primary contract
    // ------------------------------------------------------------------

    #[Test]
    public function claimFor_is_won_once_and_again_only_by_its_owner(): void
    {
        self::assertTrue($this->store->claimFor('owned-key', 'delivery-a', 600));
        self::assertTrue($this->store->claimFor('owned-key', 'delivery-a', 600), 'its owner claims it again');
        self::assertFalse($this->store->claimFor('owned-key', 'delivery-b', 600), 'another owner does not');

        self::assertTrue($this->store->markIfFirstSeen('ownerless-key', 600));
        self::assertFalse($this->store->claimFor('ownerless-key', 'delivery-a', 600), 'a key claimed with no owner is nobody\'s');
    }

    /**
     * tk-getadapter-writes-escape-transactions: a delivery received inside a transaction that rolled back left its key
     * behind, and the sender's retry of the same bytes was ignored as a copy of a delivery that was not there.
     */
    #[Test]
    public function a_claim_made_in_a_transaction_that_rolled_back_is_gone_with_it(): void
    {
        $answers = self::rolledBack(static function (OrmManager $orm): array {
            $store = new MySqlWebhookReplayStore($orm);
            $store->markSeen('marked-key');

            return [$store->claimFor('claimed-key', 'delivery-a', 600), $store->markIfFirstSeen('first-key', 600), $store->seen('marked-key'), $store->claimFor('claimed-key', 'delivery-b', 600)];
        });

        self::assertSame([true, true, true, false], $answers, 'inside, the claims hold');
        self::assertTrue($this->store->claimFor('claimed-key', 'delivery-b', 600), 'the retry is the first to claim it');
        self::assertTrue($this->store->markIfFirstSeen('first-key', 600));
        self::assertFalse($this->store->seen('marked-key'));
    }

    /** The transaction reads as of its beginning; the row that stops its insert may be younger. */
    #[Test]
    public function a_claim_that_another_worker_made_since_the_transaction_began_is_its_owners(): void
    {
        $answers = self::rolledBack(static function (OrmManager $orm): array {
            $store = new MySqlWebhookReplayStore($orm);
            $before = $store->seen('claimed-meanwhile');
            $orm->getAdapter()->execute(
                sprintf("INSERT INTO `%s` (replay_key, first_seen_at, owner) VALUES ('claimed-meanwhile', NOW(), 'delivery-a')", MySqlWebhookReplayStore::TABLE),
            );

            return [$before, $store->claimFor('claimed-meanwhile', 'delivery-a', 600), $store->claimFor('claimed-meanwhile', 'delivery-b', 600)];
        });

        self::assertSame([false, true, false], $answers);
    }

    /** A transaction that met the claim holds the row shared; whoever asks next is answered, not made to wait for its end. */
    #[Test]
    public function a_claim_met_in_an_open_transaction_is_answered_to_the_next_one_at_once(): void
    {
        $this->store->claimFor('claimed-before', 'delivery-a', 600);

        $answers = self::rolledBack(static function (OrmManager $orm): array {
            $met = (new MySqlWebhookReplayStore($orm))->claimFor('claimed-before', 'delivery-b', 600);
            // In a coroutine of its own: a transaction begun in this one would join it.
            $told = new \Swoole\Coroutine\Channel(1);
            \Swoole\Coroutine::create(static function () use ($told): void {
                $other = new OrmManager();
                try {
                    $told->push($other->getTransactionManager()->run(static function () use ($other): bool {
                        $other->getQueryAdapter()->execute('SET SESSION innodb_lock_wait_timeout = 1');

                        return (new MySqlWebhookReplayStore($other))->claimFor('claimed-before', 'delivery-a', 600);
                    }));
                } catch (\Throwable $e) {
                    $told->push($e->getMessage());
                } finally {
                    $other->shutdown();
                }
            });

            return [$met, $told->pop(10)];
        });

        self::assertSame([false, true], $answers);
    }

    #[Test]
    public function claimFor_on_a_table_with_no_owner_column_is_unavailable_not_broken(): void
    {
        $this->orm->getAdapter()->execute(sprintf('ALTER TABLE `%s` DROP COLUMN owner', MySqlWebhookReplayStore::TABLE));

        try {
            $this->store->claimFor('owned-key', 'delivery-a', 600);
            self::fail('a claim with no owner column to hold its owner passed');
        } catch (\Semitexa\Webhooks\Auth\Contract\OwnedClaimUnavailableException $e) {
            self::assertStringContainsString('orm:sync', $e->getMessage());
        } finally {
            // A later test in the run gets the default store from the container.
            $this->resetTable();
        }
    }

    #[Test]
    public function first_markIfFirstSeen_returns_true(): void
    {
        self::assertTrue($this->store->markIfFirstSeen('replay-test-first'));
    }

    #[Test]
    public function second_markIfFirstSeen_for_same_key_returns_false(): void
    {
        self::assertTrue($this->store->markIfFirstSeen('replay-test-replay'));
        self::assertFalse($this->store->markIfFirstSeen('replay-test-replay'));
    }

    #[Test]
    public function different_keys_are_independent(): void
    {
        self::assertTrue($this->store->markIfFirstSeen('replay-test-alpha'));
        self::assertTrue($this->store->markIfFirstSeen('replay-test-beta'));
    }

    #[Test]
    public function seen_returns_false_before_first_mark(): void
    {
        self::assertFalse($this->store->seen('replay-test-not-yet'));
    }

    #[Test]
    public function seen_returns_true_after_first_mark(): void
    {
        $this->store->markIfFirstSeen('replay-test-seen-after');
        self::assertTrue($this->store->seen('replay-test-seen-after'));
    }

    // ------------------------------------------------------------------
    //  TTL / expiry — Option B (blocked until cleanup)
    // ------------------------------------------------------------------

    #[Test]
    public function ttl_writes_expires_at_correctly(): void
    {
        $this->store->markIfFirstSeen('replay-test-ttl', 60);
        $row = $this->orm->getAdapter()->execute(
            sprintf('SELECT replay_key, first_seen_at, expires_at FROM `%s` WHERE replay_key = :k', MySqlWebhookReplayStore::TABLE),
            ['k' => 'replay-test-ttl'],
        )->fetchOne();
        self::assertNotNull($row);
        self::assertSame('replay-test-ttl', $row['replay_key']);
        self::assertNotNull($row['expires_at']);
        $expiresAt = new \DateTimeImmutable($row['expires_at']);
        $firstSeenAt = new \DateTimeImmutable($row['first_seen_at']);
        self::assertGreaterThanOrEqual(59, $expiresAt->getTimestamp() - $firstSeenAt->getTimestamp());
        self::assertLessThanOrEqual(61, $expiresAt->getTimestamp() - $firstSeenAt->getTimestamp());
    }

    #[Test]
    public function null_ttl_writes_null_expires_at(): void
    {
        $this->store->markIfFirstSeen('replay-test-no-ttl', null);
        $row = $this->orm->getAdapter()->execute(
            sprintf('SELECT expires_at FROM `%s` WHERE replay_key = :k', MySqlWebhookReplayStore::TABLE),
            ['k' => 'replay-test-no-ttl'],
        )->fetchOne();
        self::assertNotNull($row);
        self::assertNull($row['expires_at']);
    }

    #[Test]
    public function expired_key_remains_blocked_until_cleanup(): void
    {
        // Expired rows continue to block markIfFirstSeen until
        // cleanupExpired() removes them. This is the conservative,
        // race-free policy — delete-then-insert would reintroduce the
        // check-then-act race the atomic claim is meant to prevent.
        $this->store->markIfFirstSeen('replay-test-expired', 1);
        sleep(2);
        self::assertFalse(
            $this->store->markIfFirstSeen('replay-test-expired', 1),
            'expired row must still block — cleanup runs operationally',
        );
    }

    #[Test]
    public function cleanupExpired_removes_expired_rows_and_returns_count(): void
    {
        $this->store->markIfFirstSeen('replay-test-clean-1', 1);
        $this->store->markIfFirstSeen('replay-test-clean-2', 1);
        $this->store->markIfFirstSeen('replay-test-keep-no-ttl', null);
        $this->store->markIfFirstSeen('replay-test-keep-future', 3600);
        sleep(2);

        $deleted = $this->store->cleanupExpired();

        self::assertSame(2, $deleted, 'two ttl=1s rows expired');
        self::assertFalse($this->store->seen('replay-test-clean-1'));
        self::assertFalse($this->store->seen('replay-test-clean-2'));
        self::assertTrue($this->store->seen('replay-test-keep-no-ttl'), 'NULL expires_at row must NOT be deleted');
        self::assertTrue($this->store->seen('replay-test-keep-future'), 'future expires_at row must NOT be deleted');
    }

    /** The batch picks its keys in a derived table now, standard SQL MySQL also takes (tk-webhooks-replay-check-off-with-the-default-store). */
    #[Test]
    public function cleanupExpired_deletes_a_batch_of_at_most_its_limit(): void
    {
        foreach (['replay-test-batch-1', 'replay-test-batch-2', 'replay-test-batch-3'] as $key) {
            $this->store->markIfFirstSeen($key, 1);
        }
        $this->store->markIfFirstSeen('replay-test-batch-keep', null);
        $later = new \DateTimeImmutable('+1 hour');

        self::assertSame(2, $this->store->cleanupExpired($later, limit: 2));
        self::assertSame(1, $this->store->countExpired($later));
        self::assertSame(1, $this->store->cleanupExpired($later, limit: 2));
        self::assertTrue($this->store->seen('replay-test-batch-keep'));
    }

    #[Test]
    public function tenant_scoped_cleanup_treats_like_wildcards_in_the_tenant_id_as_literals(): void
    {
        // A tenant id containing `%` must match itself only — an unescaped
        // LIKE pattern would widen `tenant:%:` onto EVERY tenant's keys.
        $this->store->markIfFirstSeen('tenant:%:evt-wild', 1);
        $this->store->markIfFirstSeen('tenant:acme:evt-other', 1);
        $this->store->markIfFirstSeen('tenant:a_c:evt-underscore', 1);
        sleep(2);

        self::assertSame(1, $this->store->countExpired(tenantId: '%'), 'count must not widen onto other tenants');
        $deleted = $this->store->cleanupExpired(tenantId: '%');

        self::assertSame(1, $deleted, 'only the literal `%` tenant expired-key may be deleted');
        self::assertFalse($this->store->seen('tenant:%:evt-wild'));
        self::assertTrue($this->store->seen('tenant:acme:evt-other'), 'another tenant\'s key was swept by the wildcard');
        self::assertTrue($this->store->seen('tenant:a_c:evt-underscore'), 'another tenant\'s key was swept by the wildcard');

        // `_` matches any single char unescaped: tenant `a_c` must not sweep `abc`.
        $this->store->markIfFirstSeen('tenant:abc:evt-single', 1);
        sleep(2);
        self::assertSame(1, $this->store->cleanupExpired(tenantId: 'a_c'), 'underscore must be literal');
        self::assertTrue($this->store->seen('tenant:abc:evt-single'), 'tenant abc swept by an unescaped `_`');

        // `!` is the ESCAPE character itself — a tenant id containing it must
        // be doubled by likeEscape, not corrupt the pattern.
        $this->store->markIfFirstSeen('tenant:bang!!:evt-escape', 1);
        sleep(2);
        self::assertSame(1, $this->store->countExpired(tenantId: 'bang!!'), 'escape char in the tenant id must stay literal');
        self::assertSame(1, $this->store->cleanupExpired(tenantId: 'bang!!'));
        self::assertFalse($this->store->seen('tenant:bang!!:evt-escape'));
        self::assertTrue($this->store->seen('tenant:abc:evt-single'), 'other tenants untouched by the bang cleanup');
    }

    #[Test]
    public function key_freed_by_cleanupExpired_can_be_reclaimed(): void
    {
        $this->store->markIfFirstSeen('replay-test-recycle', 1);
        sleep(2);
        $this->store->cleanupExpired();
        self::assertTrue(
            $this->store->markIfFirstSeen('replay-test-recycle', 60),
            'after cleanup, the same key is once again first-seen',
        );
    }

    // ------------------------------------------------------------------
    //  Cross-instance / cross-worker simulation
    // ------------------------------------------------------------------

    #[Test]
    public function two_separate_store_instances_share_the_database(): void
    {
        // Simulates two PHP workers, each with their own MySqlWebhookReplayStore
        // wrapping the same OrmManager (same DB). The atomicity guarantee
        // comes from the DB primary-key constraint, not from sharing state in
        // PHP — pin that.
        $a = new MySqlWebhookReplayStore($this->orm);
        $b = new MySqlWebhookReplayStore($this->orm);
        self::assertTrue($a->markIfFirstSeen('replay-test-cross-A'));
        self::assertFalse($b->markIfFirstSeen('replay-test-cross-A'));
    }

    #[Test]
    public function duplicate_key_is_handled_as_false_not_as_fatal(): void
    {
        // Pinning that INSERT IGNORE behavior reaches PHP as a clean false,
        // not as a thrown PDO exception. This is what makes the contract
        // safe for callers that don't wrap markIfFirstSeen in try/catch.
        $this->store->markIfFirstSeen('replay-test-no-throw');
        $threw = false;
        try {
            $second = $this->store->markIfFirstSeen('replay-test-no-throw');
            self::assertFalse($second);
        } catch (\Throwable) {
            $threw = true;
        }
        self::assertFalse($threw, 'duplicate must not throw');
    }

    // ------------------------------------------------------------------
    //  Compatibility with seen / markSeen / clear
    // ------------------------------------------------------------------

    #[Test]
    public function legacy_markSeen_remains_callable_for_compat(): void
    {
        $this->store->markSeen('replay-test-legacy-mark');
        self::assertTrue($this->store->seen('replay-test-legacy-mark'));
        self::assertFalse(
            $this->store->markIfFirstSeen('replay-test-legacy-mark'),
            'after legacy markSeen, markIfFirstSeen must report not-first',
        );
    }

    #[Test]
    public function clear_wipes_every_row(): void
    {
        $this->store->markIfFirstSeen('replay-test-clear-1');
        $this->store->markIfFirstSeen('replay-test-clear-2');
        $this->store->clear();
        self::assertFalse($this->store->seen('replay-test-clear-1'));
        self::assertFalse($this->store->seen('replay-test-clear-2'));
        self::assertTrue($this->store->markIfFirstSeen('replay-test-clear-1'), 'after clear, key reclaimable');
    }
}
