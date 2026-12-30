<?php

declare(strict_types=1);

namespace Semitexa\Webhooks\Tests\Support;

use Semitexa\Orm\OrmManager;

/**
 * A transaction on a pool of several connections, rolled back. In CLI the pool
 * is one connection, so a statement that goes round the caller's transaction
 * shows only here, in a coroutine.
 */
trait RollsBackAPooledTransaction
{
    /**
     * @param \Closure(OrmManager): mixed $inside
     * @return mixed what $inside answered
     */
    private static function rolledBack(\Closure $inside): mixed
    {
        $answer = null;
        $failure = null;
        $hooks = \Swoole\Runtime::getHookFlags();
        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        try {
            \Swoole\Coroutine\run(static function () use ($inside, &$answer, &$failure): void {
                $orm = new OrmManager();
                $rollBack = new \RuntimeException('deliberate rollback');
                try {
                    $orm->getTransactionManager()->run(static function () use ($inside, $orm, $rollBack, &$answer): void {
                        $answer = $inside($orm);
                        throw $rollBack;
                    });
                } catch (\Throwable $e) {
                    // The deliberate one alone is expected, by identity.
                    $failure = $e === $rollBack ? null : $e;
                } finally {
                    $orm->shutdown();
                }
            });
        } finally {
            // Off outside a coroutine (left on, PDO breaks in later tests), and every later run() hooks as it did before.
            \Swoole\Runtime::enableCoroutine(0);
            \Swoole\Coroutine::set(['hook_flags' => $hooks ?: SWOOLE_HOOK_ALL]);
        }

        return $failure === null ? $answer : throw $failure;
    }
}
