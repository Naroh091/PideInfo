<?php

declare(strict_types=1);

namespace App\Mcp\Dto;

use App\Entity\AccessRequestList;
use App\Entity\User;

/**
 * Lightweight serializable summary of an AccessRequestList for MCP responses.
 */
final readonly class RequestListSummary
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $description,
        public string $visibility,
        public string $visibilityLabel,
        public ?string $color,
        public ?string $icon,
        public bool $ownedByMe,
        public int $requestCount,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    /**
     * @param int $requestCount Requests of the list that the viewer is allowed to see.
     */
    public static function fromEntity(AccessRequestList $list, User $viewer, int $requestCount): self
    {
        return new self(
            id: $list->getId()->toRfc4122(),
            name: $list->getName(),
            description: $list->getDescription(),
            visibility: $list->getVisibility(),
            visibilityLabel: $list->getVisibilityLabel(),
            color: $list->getColor(),
            icon: $list->getIcon(),
            ownedByMe: $list->getUser()->getId()->equals($viewer->getId()),
            requestCount: $requestCount,
            createdAt: $list->getCreatedAt()->format(\DATE_ATOM),
            updatedAt: $list->getUpdatedAt()->format(\DATE_ATOM),
        );
    }
}
