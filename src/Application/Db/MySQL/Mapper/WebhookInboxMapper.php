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
    /** In the row's metadata, and nowhere else: its body is not text, and is kept in base64. */
    private const string BODY_IN_BASE64 = 'raw_body_in_base64';

    public function toDomain(object $resourceModel): object
    {
        $resourceModel instanceof WebhookInboxResourceModel || throw new \InvalidArgumentException('Unexpected resource model.');
        /** @var array<string, mixed>|null $metadata */
        $metadata = $resourceModel->metadataJson !== null ? json_decode($resourceModel->metadataJson, true, 512, JSON_THROW_ON_ERROR) : null;
        $inBase64 = ($metadata[self::BODY_IN_BASE64] ?? false) === true;
        unset($metadata[self::BODY_IN_BASE64]);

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
            rawBody: $inBase64 ? base64_decode((string) $resourceModel->rawBody) : $resourceModel->rawBody,
            rawBodySha256: $resourceModel->rawBodySha256,
            parsedEventType: $resourceModel->parsedEventType,
            firstReceivedAt: $resourceModel->firstReceivedAt,
            lastReceivedAt: $resourceModel->lastReceivedAt,
            processingStartedAt: $resourceModel->processingStartedAt,
            processedAt: $resourceModel->processedAt,
            failedAt: $resourceModel->failedAt,
            duplicateCount: $resourceModel->duplicateCount,
            lastError: $resourceModel->lastError,
            metadata: $inBase64 && $metadata === [] ? null : $metadata,
            createdAt: $resourceModel->createdAt ?? new \DateTimeImmutable(),
        );
    }

    public function toSourceModel(object $domainModel): object
    {
        $domainModel instanceof InboundDelivery || throw new \InvalidArgumentException('Unexpected domain model.');
        // A sender's body is any bytes, and the column is text: MySQL refuses all of it over one byte that is
        // no part of a character. Not repaired, as what only describes the request is: a replay runs these bytes.
        $body = $domainModel->getRawBody();
        $metadata = $domainModel->getMetadata();
        if ($body !== null && preg_match('//u', $body) !== 1) {
            $body = base64_encode($body);
            $metadata = [self::BODY_IN_BASE64 => true] + ($metadata ?? []);
        }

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
            rawBody: $body,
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
            metadataJson: $metadata !== null ? json_encode($metadata, JSON_THROW_ON_ERROR) : null,
            createdAt: $domainModel->getCreatedAt(),
            updatedAt: new \DateTimeImmutable(),
        );
    }
}
