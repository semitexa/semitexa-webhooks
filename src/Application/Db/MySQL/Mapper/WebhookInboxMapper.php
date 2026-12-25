<?php

declare(strict_types=1);

namespace Semitexa\Webhooks\Application\Db\MySQL\Mapper;

use Semitexa\Core\Support\Str;
use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;
use Semitexa\Webhooks\Application\Db\MySQL\Model\WebhookInboxResourceModel;
use Semitexa\Webhooks\Domain\Model\InboundDelivery;
use Semitexa\Webhooks\Domain\Enum\InboundStatus;
use Semitexa\Webhooks\Domain\Enum\SignatureStatus;

#[AsMapper(resourceModel: WebhookInboxResourceModel::class, domainModel: InboundDelivery::class)]
final class WebhookInboxMapper implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        $resourceModel instanceof WebhookInboxResourceModel || throw new \InvalidArgumentException('Unexpected resource model.');
        /** @var array<string, mixed>|null $metadata */
        $metadata = $resourceModel->metadataJson !== null ? json_decode($resourceModel->metadataJson, true, 512, JSON_THROW_ON_ERROR) : null;

        return new InboundDelivery(
            id: $resourceModel->id,
            endpointDefinitionId: $resourceModel->endpointDefinitionId,
            providerKey: $resourceModel->providerKey,
            endpointKey: $resourceModel->endpointKey,
            tenantId: $resourceModel->tenantId,
            providerEventId: $resourceModel->providerEventId,
            dedupeKey: $resourceModel->dedupeKey,
            signatureStatus: SignatureStatus::from($resourceModel->signatureStatus),
            status: InboundStatus::from($resourceModel->status),
            contentType: $resourceModel->contentType,
            httpMethod: $resourceModel->httpMethod,
            requestUri: $resourceModel->requestUri,
            headers: $resourceModel->headersJson !== null ? json_decode($resourceModel->headersJson, true, 512, JSON_THROW_ON_ERROR) : null,
            rawBody: self::asItCame($resourceModel->rawBody, $resourceModel->rawBodySha256),
            rawBodySha256: $resourceModel->rawBodySha256,
            parsedEventType: $resourceModel->parsedEventType,
            firstReceivedAt: $resourceModel->firstReceivedAt,
            lastReceivedAt: $resourceModel->lastReceivedAt,
            processingStartedAt: $resourceModel->processingStartedAt,
            processedAt: $resourceModel->processedAt,
            failedAt: $resourceModel->failedAt,
            duplicateCount: $resourceModel->duplicateCount,
            lastError: $resourceModel->lastError,
            metadata: $metadata,
            createdAt: $resourceModel->createdAt ?? new \DateTimeImmutable(),
        );
    }

    public function toSourceModel(object $domainModel): object
    {
        $domainModel instanceof InboundDelivery || throw new \InvalidArgumentException('Unexpected domain model.');

        return new WebhookInboxResourceModel(
            id: $domainModel->getId(),
            endpointDefinitionId: $domainModel->getEndpointDefinitionId(),
            providerKey: $domainModel->getProviderKey(),
            endpointKey: $domainModel->getEndpointKey(),
            tenantId: $domainModel->getTenantId(),
            providerEventId: $domainModel->getProviderEventId(),
            dedupeKey: $domainModel->getDedupeKey(),
            signatureStatus: $domainModel->getSignatureStatus()->value,
            status: $domainModel->getStatus()->value,
            contentType: $domainModel->getContentType(),
            httpMethod: $domainModel->getHttpMethod(),
            requestUri: $domainModel->getRequestUri(),
            headersJson: $domainModel->getHeaders() !== null ? json_encode($domainModel->getHeaders(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) : null,
            rawBody: self::asText($domainModel->getRawBody(), $domainModel->getRawBodySha256()),
            rawBodySha256: $domainModel->getRawBodySha256(),
            parsedEventType: $domainModel->getParsedEventType(),
            firstReceivedAt: $domainModel->getFirstReceivedAt(),
            lastReceivedAt: $domainModel->getLastReceivedAt(),
            processingStartedAt: $domainModel->getProcessingStartedAt(),
            processedAt: $domainModel->getProcessedAt(),
            failedAt: $domainModel->getFailedAt(),
            duplicateCount: $domainModel->getDuplicateCount(),
            // The processor's exception. Refused, the row stayed Processing: every retry of the sender
            // was a duplicate of it, and the event was lost.
            lastError: $domainModel->getLastError() === null ? null : Str::utf8($domainModel->getLastError()),
            metadataJson: $domainModel->getMetadata() !== null ? json_encode($domainModel->getMetadata(), JSON_THROW_ON_ERROR) : null,
            createdAt: $domainModel->getCreatedAt(),
            updatedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * A sender's body is any bytes, and its column is text: MySQL refuses all of it over one byte that is no
     * part of a character. Such a body is kept in base64, and not repaired, as what only describes the request
     * is: a replay runs these bytes. The row's hash is of the bytes that came, so it says what the column holds.
     */
    private static function asText(?string $body, string $sha256): ?string
    {
        return $body !== null && preg_match('//u', $body) !== 1 && hash('sha256', $body) === $sha256 ? base64_encode($body) : $body;
    }

    private static function asItCame(?string $kept, string $sha256): ?string
    {
        $body = base64_decode($kept ?? '', true);

        return $kept !== null && $body !== false && hash('sha256', $body) === $sha256 ? $body : $kept;
    }
}
