<?php

declare(strict_types=1);

namespace Semitexa\Webhooks\Tests\Unit\Db;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Webhooks\Application\Db\MySQL\Mapper\WebhookInboxMapper;
use Semitexa\Webhooks\Application\Db\MySQL\Model\WebhookInboxResourceModel;
use Semitexa\Webhooks\Domain\Enum\InboundStatus;
use Semitexa\Webhooks\Domain\Enum\SignatureStatus;
use Semitexa\Webhooks\Domain\Model\InboundDelivery;

/** A row holds text, and a sender's body is any bytes: they come out as they went in. */
final class WebhookInboxMapperTest extends TestCase
{
    /** @param array<string, mixed>|null $metadata */
    #[Test]
    #[DataProvider('bodies')]
    public function a_body_is_read_back_byte_for_byte_and_its_row_is_text(?string $body, ?string $kept, ?array $metadata = null): void
    {
        $mapper = new WebhookInboxMapper();
        $row = $mapper->toSourceModel($this->delivery($body, $metadata));
        self::assertInstanceOf(WebhookInboxResourceModel::class, $row);
        $read = $mapper->toDomain($row);
        self::assertInstanceOf(InboundDelivery::class, $read);

        self::assertSame($kept, $row->rawBody);
        self::assertSame([$body, $metadata], [$read->getRawBody(), $read->getMetadata()], 'how it is kept is the row\'s own matter');
        // Written again, as every step of a delivery writes it.
        $again = $mapper->toSourceModel($read);
        self::assertInstanceOf(WebhookInboxResourceModel::class, $again);
        self::assertSame([$row->rawBody, $row->metadataJson], [$again->rawBody, $again->metadataJson]);
    }

    /** @return iterable<string, array{0: ?string, 1: ?string, 2?: array<string, mixed>}> */
    public static function bodies(): iterable
    {
        $every = implode('', array_map(chr(...), range(0, 255)));
        yield 'none' => [null, null];
        yield 'an empty one' => ['', ''];
        yield 'UTF-8 stays readable' => ['{"name":"Їжак"}', '{"name":"Їжак"}'];
        yield 'text that is base64 already' => ['0KfQsNC5', '0KfQsNC5'];
        yield 'windows-1251' => ["<a>\xc7\xe0\xec\xee\xe2</a>", 'PGE+x+Ds7uI8L2E+'];
        yield 'every byte there is' => [$every, base64_encode($every)];
        yield 'cut inside a letter' => ["\u{407}\xd0", '0IfQ'];
        yield 'a delivery with metadata of its own, text' => ['{}', '{}', ['source' => 'poll']];
        yield 'a delivery with metadata of its own, bytes' => ["\xff", '/w==', ['source' => 'poll']];
    }

    /** They only describe the request: a letter nobody can read is marked, and the rest is there. */
    #[Test]
    public function headers_that_are_not_utf8_are_kept_with_a_mark(): void
    {
        $mapper = new WebhookInboxMapper();
        $row = $mapper->toSourceModel($this->delivery('{}', null, ['X-Shop' => "\xc7\xe0\xec\xee\xe2 7", 'X-List' => ["caf\xe9"]]));

        $read = $mapper->toDomain($row);
        self::assertInstanceOf(InboundDelivery::class, $read);
        self::assertSame(['X-Shop' => str_repeat("\u{FFFD}", 5) . ' 7', 'X-List' => ["caf\u{FFFD}"]], $read->getHeaders());
    }

    /**
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed> $headers
     */
    private function delivery(?string $body, ?array $metadata, array $headers = []): InboundDelivery
    {
        $at = new \DateTimeImmutable('2026-12-25 12:00:00');

        return new InboundDelivery(
            id: 'delivery', endpointDefinitionId: 'endpoint', providerKey: 'partner', endpointKey: 'partner', tenantId: null,
            providerEventId: null, dedupeKey: 'key', signatureStatus: SignatureStatus::Verified, status: InboundStatus::Received,
            contentType: 'application/xml', httpMethod: 'POST', requestUri: '/webhooks/partner', headers: $headers,
            rawBody: $body, rawBodySha256: hash('sha256', (string) $body), parsedEventType: null,
            firstReceivedAt: $at, lastReceivedAt: $at, metadata: $metadata, createdAt: $at,
        );
    }
}
