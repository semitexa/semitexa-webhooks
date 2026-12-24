<?php

declare(strict_types=1);

namespace Semitexa\Webhooks\Tests\Unit\Db;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Webhooks\Application\Db\MySQL\Mapper\WebhookAttemptMapper;
use Semitexa\Webhooks\Application\Db\MySQL\Model\WebhookAttemptResourceModel;
use Semitexa\Webhooks\Domain\Enum\WebhookDirection;
use Semitexa\Webhooks\Domain\Model\WebhookAttempt;

final class WebhookAttemptMapperTest extends TestCase
{
    /**
     * The message is an exception's: any length, any bytes. MySQL refuses both ("1406 Data too long",
     * "1366 Incorrect string value"), and the worker stopped on the journal of an outcome it had saved.
     */
    #[Test]
    public function an_attempt_is_journalled_whatever_was_said(): void
    {
        $said = [
            'nothing'      => [null, null],
            'a sentence'   => ['HTTP 500 response', 'HTTP 500 response'],
            'a long one'   => [str_repeat('ї', 600), str_repeat('ї', 512)],
            'not in UTF-8' => ["acc\xe8s refus\xe9", "acc\u{FFFD}s refus\u{FFFD}"],
        ];

        $journalled = array_map(static function (array $message): ?string {
            $row = (new WebhookAttemptMapper())->toSourceModel(new WebhookAttempt(
                id: random_bytes(16),
                direction: WebhookDirection::Outbound,
                inboxId: null,
                outboxId: random_bytes(16),
                eventType: 'failed',
                attemptNumber: 1,
                statusBefore: 'delivering',
                statusAfter: 'failed',
                workerId: 'worker-A',
                httpStatus: null,
                message: $message[0],
                details: null,
            ));
            self::assertInstanceOf(WebhookAttemptResourceModel::class, $row);

            return $row->message;
        }, $said);

        self::assertSame(array_map(static fn (array $message): ?string => $message[1], $said), $journalled);
    }
}
