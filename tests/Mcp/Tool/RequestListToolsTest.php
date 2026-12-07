<?php

declare(strict_types=1);

namespace App\Tests\Mcp\Tool;

use App\Entity\AccessRequest;
use App\Entity\AccessRequestList;
use App\Entity\ApplicableLaw;
use App\Entity\PublicBody;
use App\Entity\User;
use App\Mcp\Tool\GetRequestListTool;
use App\Mcp\Tool\ListRequestListsTool;
use App\Repository\AccessRequestListItemRepository;
use App\Repository\AccessRequestListRepository;
use App\Security\OAuth2\OAuthTokenContext;
use Mcp\Exception\InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

/**
 * Hermetic tests (no kernel, no database) for the MCP list tools: the
 * repositories are mocked, so what is checked here is the tool contract —
 * scope, ownership/visibility handling, clamping and output shape. The
 * visibility SQL itself lives in AccessRequestListRepository /
 * AccessRequestListItemRepository.
 */
final class RequestListToolsTest extends TestCase
{
    private User $user;
    /** @var AccessRequestListRepository&MockObject */
    private AccessRequestListRepository $lists;
    /** @var AccessRequestListItemRepository&MockObject */
    private AccessRequestListItemRepository $items;

    protected function setUp(): void
    {
        $this->user = $this->makeUser('me');
        $this->lists = $this->createMock(AccessRequestListRepository::class);
        $this->items = $this->createMock(AccessRequestListItemRepository::class);
    }

    public function testListToolReturnsOwnAndSharedListsWithCounts(): void
    {
        $mine = $this->makeList('Mis contratos menores', $this->user, AccessRequestList::VISIBILITY_PRIVATE);
        $shared = $this->makeList('Equipo', $this->makeUser('other'), AccessRequestList::VISIBILITY_SHARED);
        $empty = $this->makeList('Vacía', $this->user, AccessRequestList::VISIBILITY_PRIVATE);

        $this->lists->method('findVisibleToUser')->with($this->user)->willReturn([$mine, $shared, $empty]);
        $this->items->method('countVisibleRequestsByLists')->willReturn([
            $mine->getId()->toRfc4122() => 4,
            $shared->getId()->toRfc4122() => 2,
        ]);

        $result = $this->listTool()();

        self::assertSame(3, $result['count']);
        [$a, $b, $c] = $result['lists'];
        self::assertSame($mine->getId()->toRfc4122(), $a->id);
        self::assertTrue($a->ownedByMe);
        self::assertSame(4, $a->requestCount);
        self::assertSame('private', $a->visibility);
        self::assertFalse($b->ownedByMe, 'a list shared by a colleague is not mine');
        self::assertSame('shared', $b->visibility);
        self::assertSame(2, $b->requestCount);
        self::assertSame(0, $c->requestCount, 'lists absent from the count map have no visible requests');
    }

    public function testListToolRequiresReadScope(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->listTool(['mcp:documents'])();
    }

    public function testGetToolReturnsListAndPaginatedRequests(): void
    {
        $list = $this->makeList('Seguimiento', $this->user, AccessRequestList::VISIBILITY_PRIVATE);
        $request = $this->makeRequest('Contratos menores Paradores');

        $this->lists->expects(self::once())->method('findOneVisibleToUser')
            ->with(self::callback(static fn (Uuid $id) => $id->equals($list->getId())), $this->user)
            ->willReturn($list);
        $this->items->method('countVisibleRequests')->with($list, $this->user)->willReturn(7);
        $this->items->expects(self::once())->method('findVisibleRequests')
            ->with($list, $this->user, 2, 5)
            ->willReturn([$request]);

        $result = $this->getTool()($list->getId()->toRfc4122(), 5, 2);

        self::assertSame('Seguimiento', $result['list']->name);
        self::assertSame(7, $result['list']->requestCount);
        self::assertSame(7, $result['total']);
        self::assertSame(1, $result['count']);
        self::assertSame(2, $result['page']);
        self::assertSame(5, $result['limit']);
        self::assertSame('Contratos menores Paradores', $result['requests'][0]->title);
        self::assertSame($request->getId()->toRfc4122(), $result['requests'][0]->id);
    }

    public function testGetToolClampsLimitAndPage(): void
    {
        $list = $this->makeList('L', $this->user, AccessRequestList::VISIBILITY_PRIVATE);
        $this->lists->method('findOneVisibleToUser')->willReturn($list);
        $this->items->method('countVisibleRequests')->willReturn(0);
        $this->items->expects(self::exactly(2))->method('findVisibleRequests')
            ->willReturnCallback(function (AccessRequestList $l, User $u, int $page, int $limit): array {
                self::assertContains([$page, $limit], [[1, 100], [1, 1]]);

                return [];
            });

        $id = $list->getId()->toRfc4122();
        self::assertSame(100, $this->getTool()($id, 5000, 0)['limit']);
        self::assertSame(1, $this->getTool()($id, -3, -1)['limit']);
    }

    public function testGetToolRejectsMalformedId(): void
    {
        $this->lists->expects(self::never())->method('findOneVisibleToUser');

        $this->expectException(InvalidArgumentException::class);
        $this->getTool()('not-a-uuid');
    }

    public function testGetToolHidesListsTheUserCannotSee(): void
    {
        // Someone else's private list and a list that does not exist look the same.
        $this->lists->method('findOneVisibleToUser')->willReturn(null);
        $this->items->expects(self::never())->method('findVisibleRequests');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('List not found.');
        $this->getTool()(Uuid::v7()->toRfc4122());
    }

    public function testGetToolRequiresReadScope(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->getTool(['mcp:documents'])(Uuid::v7()->toRfc4122());
    }

    /** @param list<string> $scopes */
    private function context(array $scopes): OAuthTokenContext
    {
        $context = new OAuthTokenContext();
        $context->set($this->user->getId()->toRfc4122(), 'test-client', 'token-id', $scopes);

        return $context;
    }

    private function security(): Security
    {
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($this->user);

        return $security;
    }

    /** @param list<string> $scopes */
    private function listTool(array $scopes = ['mcp:read']): ListRequestListsTool
    {
        return new ListRequestListsTool($this->security(), $this->context($scopes), $this->lists, $this->items);
    }

    /** @param list<string> $scopes */
    private function getTool(array $scopes = ['mcp:read']): GetRequestListTool
    {
        return new GetRequestListTool($this->security(), $this->context($scopes), $this->lists, $this->items);
    }

    private function makeUser(string $name): User
    {
        $user = new User();
        $user->setEmail($name . '@example.com');
        $user->setPassword('x');
        $user->setFirstName($name);
        $user->setLastName('Test');

        return $user;
    }

    private function makeList(string $name, User $owner, string $visibility): AccessRequestList
    {
        return (new AccessRequestList())
            ->setName($name)
            ->setUser($owner)
            ->setVisibility($visibility);
    }

    private function makeRequest(string $title): AccessRequest
    {
        $body = new PublicBody();
        $body->setName('Organismo de prueba');
        $law = new ApplicableLaw();
        $law->setName('Ley 19/2013');
        $law->setShortCode('LTBG');

        $request = new AccessRequest();
        $request->setPublicBody($body);
        $request->setApplicableLaw($law);
        $request->setTitle($title);
        $request->setDescription('Fixture');

        return $request;
    }
}
