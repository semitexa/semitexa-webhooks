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

/** A row holds text, and a sender's body is any bytes: they come out as they went in, told apart by the row's hash. */
final class WebhookInboxMapperTest extends TestCase
{
    #[Test]
    #[DataProvider('bodies')]
    public function a_body_is_read_back_byte_for_byte_and_its_row_is_text(?string $body, ?string $kept, ?string $sha256 = null): void
    {
        $mapper = new WebhookInboxMapper();
        $row = $mapper->toSourceModel($this->delivery($body, sha256: $sha256));
        self::assertInstanceOf(WebhookInboxResourceModel::class, $row);
        $read = $mapper->toDomain($row);
        self::assertInstanceOf(InboundDelivery::class, $read);

        self::assertSame($kept, $row->rawBody);
        self::assertSame($body, $read->getRawBody());
        // Written again, as every step of a delivery writes it.
        $again = $mapper->toSourceModel($read);
        self::assertInstanceOf(WebhookInboxResourceModel::class, $again);
        self::assertSame($kept, $again->rawBody);
    }

    /** @return iterable<string, array{0: ?string, 1: ?string, 2?: string}> */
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
        // An unsigned request keeps the head of its body and the hash of all of it.
        yield 'a head of a longer one' => ['{"a":', '{"a":', hash('sha256', '{"a":1}')];
        yield 'a head that is base64' => ['0KfQsNC5', '0KfQsNC5', hash('sha256', '0KfQsNC5!')];
        // Nothing could tell these bytes from their base64 again: the database refuses them, as it always did.
        yield 'bytes under another hash' => ["\xff", "\xff", hash('sha256', 'another')];
    }

    /** What the row does with a body is no business of the delivery's own metadata. */
    #[Test]
    public function the_metadata_of_a_delivery_is_what_it_was(): void
    {
        $mapper = new WebhookInboxMapper();
        foreach (['{}', "\xff"] as $body) {
            foreach ([null, [], ['source' => 'poll']] as $metadata) {
                $read = $mapper->toDomain($mapper->toSourceModel($this->delivery($body, $metadata)));
                self::assertInstanceOf(InboundDelivery::class, $read);
                self::assertSame([$body, $metadata], [$read->getRawBody(), $read->getMetadata()]);
            }
        }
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
    private function delivery(?string $body, ?array $metadata = null, array $headers = [], ?string $sha256 = null): InboundDelivery
    {
        $at = new \DateTimeImmutable('2026-12-25 12:00:00');

        return new InboundDelivery(
            id: 'delivery', endpointDefinitionId: 'endpoint', providerKey: 'partner', endpointKey: 'partner', tenantId: null,
            providerEventId: null, dedupeKey: 'key', signatureStatus: SignatureStatus::Verified, status: InboundStatus::Received,
            contentType: 'application/xml', httpMethod: 'POST', requestUri: '/webhooks/partner', headers: $headers,
            rawBody: $body, rawBodySha256: $sha256 ?? hash('sha256', (string) $body), parsedEventType: null,
            firstReceivedAt: $at, lastReceivedAt: $at, metadata: $metadata, createdAt: $at,
        );
    }
}
