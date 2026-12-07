<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\User;
use App\Mcp\Dto\AccessRequestSummary;
use App\Mcp\Dto\RequestListSummary;
use App\Repository\AccessRequestListItemRepository;
use App\Repository\AccessRequestListRepository;
use App\Security\OAuth2\OAuthTokenContext;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\InvalidArgumentException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Uid\Uuid;

/**
 * Return one request list and a page of its requests, in list order.
 */
#[McpTool(
    name: 'get_request_list',
    description: 'Devuelve una lista de solicitudes del usuario (o compartida por su organización) y las solicitudes que contiene, paginadas y en el orden de la lista. Solo incluye las solicitudes que el usuario puede ver.',
)]
final class GetRequestListTool
{
    public function __construct(
        private readonly Security $security,
        private readonly OAuthTokenContext $tokenContext,
        private readonly AccessRequestListRepository $listRepository,
        private readonly AccessRequestListItemRepository $listItemRepository,
    ) {
    }

    /**
     * @param string $listId UUID of the list (from list_request_lists).
     * @param int    $limit  Maximum requests to return (1-100, default 50).
     * @param int    $page   1-based page number for pagination.
     *
     * @return array{list: RequestListSummary, requests: list<AccessRequestSummary>, page: int, limit: int, count: int, total: int}
     */
    public function __invoke(string $listId, int $limit = 50, int $page = 1): array
    {
        $this->tokenContext->requireScope('mcp:read');
        $user = $this->requireUser();

        if (!Uuid::isValid($listId)) {
            throw new InvalidArgumentException('Invalid list id.');
        }

        // Same error for "does not exist" and "not visible to you": no existence leak.
        $list = $this->listRepository->findOneVisibleToUser(Uuid::fromString($listId), $user);
        if (null === $list) {
            throw new InvalidArgumentException('List not found.');
        }

        $limit = max(1, min(100, $limit));
        $page = max(1, $page);

        $total = $this->listItemRepository->countVisibleRequests($list, $user);
        $requests = array_map(
            static fn ($entity) => AccessRequestSummary::fromEntity($entity),
            $this->listItemRepository->findVisibleRequests($list, $user, $page, $limit),
        );

        return [
            'list' => RequestListSummary::fromEntity($list, $user, $total),
            'requests' => $requests,
            'page' => $page,
            'limit' => $limit,
            'count' => count($requests),
            'total' => $total,
        ];
    }

    private function requireUser(): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new \RuntimeException('No authenticated PideInfo user in MCP request.');
        }

        return $user;
    }
}
