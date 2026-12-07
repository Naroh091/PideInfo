<?php

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Entity\User;
use App\Mcp\Dto\RequestListSummary;
use App\Repository\AccessRequestListItemRepository;
use App\Repository\AccessRequestListRepository;
use App\Security\OAuth2\OAuthTokenContext;
use Mcp\Capability\Attribute\McpTool;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * List the request lists (carpetas) the authenticated user can see: their own
 * lists plus the lists their organization shares.
 */
#[McpTool(
    name: 'list_request_lists',
    description: 'Lista las listas de solicitudes del usuario autenticado (propias y compartidas por su organización), con el número de solicitudes de cada una. Usa get_request_list para ver las solicitudes de una lista.',
)]
final class ListRequestListsTool
{
    public function __construct(
        private readonly Security $security,
        private readonly OAuthTokenContext $tokenContext,
        private readonly AccessRequestListRepository $listRepository,
        private readonly AccessRequestListItemRepository $listItemRepository,
    ) {
    }

    /**
     * @return array{lists: list<RequestListSummary>, count: int}
     */
    public function __invoke(): array
    {
        $this->tokenContext->requireScope('mcp:read');
        $user = $this->requireUser();

        $lists = $this->listRepository->findVisibleToUser($user);
        $counts = $this->listItemRepository->countVisibleRequestsByLists($lists, $user);

        $summaries = array_map(
            static fn ($list) => RequestListSummary::fromEntity(
                $list,
                $user,
                $counts[$list->getId()->toRfc4122()] ?? 0,
            ),
            $lists,
        );

        return [
            'lists' => $summaries,
            'count' => count($summaries),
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
