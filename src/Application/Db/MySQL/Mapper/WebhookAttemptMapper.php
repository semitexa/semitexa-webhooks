<?php

declare(strict_types=1);

namespace Semitexa\Webhooks\Application\Db\MySQL\Mapper;

use Semitexa\Core\Support\Str;
use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;
use Semitexa\Webhooks\Application\Db\MySQL\Model\WebhookAttemptResourceModel;
use Semitexa\Webhooks\Domain\Model\WebhookAttempt;
use Semitexa\Webhooks\Domain\Enum\WebhookDirection;

#[AsMapper(
    resourceModel: WebhookAttemptResourceModel::class,
    domainModel: WebhookAttempt::class
)]
final class WebhookAttemptMapper implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        $resourceModel instanceof WebhookAttemptResourceModel || throw new \InvalidArgumentException('Unexpected resource model.');

        return new WebhookAttempt(
            id: $resourceModel->id,
            direction: WebhookDirection::from($resourceModel->direction),
            inboxId: $resourceModel->inboxId,
            outboxId: $resourceModel->outboxId,
            eventType: $resourceModel->eventType,
            attemptNumber: $resourceModel->attemptNumber,
            statusBefore: $resourceModel->statusBefore,
            statusAfter: $resourceModel->statusAfter,
            workerId: $resourceModel->workerId,
            httpStatus: $resourceModel->httpStatus,
            message: $resourceModel->message,
            details: $resourceModel->detailsJson !== null ? json_decode($resourceModel->detailsJson, true, 512, JSON_THROW_ON_ERROR) : null,
            createdAt: $resourceModel->createdAt,
        );
    }

    public function toSourceModel(object $domainModel): object
    {
        $domainModel instanceof WebhookAttempt || throw new \InvalidArgumentException('Unexpected domain model.');

        return new WebhookAttemptResourceModel(
            id: $domainModel->getId(),
            direction: $domainModel->getDirection()->value,
            inboxId: $domainModel->getInboxId(),
            outboxId: $domainModel->getOutboxId(),
            eventType: $domainModel->getEventType(),
            attemptNumber: $domainModel->getAttemptNumber(),
            statusBefore: $domainModel->getStatusBefore(),
            statusAfter: $domainModel->getStatusAfter(),
            workerId: $domainModel->getWorkerId(),
            httpStatus: $domainModel->getHttpStatus(),
            // An exception's message has any length and any bytes. Refused, it stopped the worker, and
            // turned a request whose processor had failed into a 500, both after the outcome was saved.
            message: $domainModel->getMessage() === null ? null : Str::clip($domainModel->getMessage(), WebhookAttemptResourceModel::MESSAGE_LENGTH),
            detailsJson: $domainModel->getDetails() !== null ? json_encode($domainModel->getDetails(), JSON_THROW_ON_ERROR) : null,
            createdAt: $domainModel->getCreatedAt(),
        );
    }
}
