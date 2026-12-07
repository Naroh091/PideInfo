<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\AccessRequest;
use App\Entity\AccessRequestList;
use App\Entity\AccessRequestListItem;
use App\Entity\ApplicableLaw;
use App\Entity\Organization;
use App\Entity\PublicBody;
use App\Entity\User;
use App\Repository\AccessRequestListItemRepository;
use App\Repository\AccessRequestListRepository;
use App\Tests\Support\PurgesAccessRequestFixtures;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Visibility rules behind the MCP list tools (`list_request_lists`,
 * `get_request_list`):
 *  - a list is visible to its owner, and to the members of its organization
 *    when it is `shared`; a private list of a colleague is not;
 *  - inside a list, a request is visible to its owner, or to the members of its
 *    organization when `sharedWithOrganization` is set. A shared list never
 *    exposes a colleague's personal request.
 */
final class RequestListRepositoryTest extends KernelTestCase
{
    use PurgesAccessRequestFixtures;

    /** @var list<string> */
    private array $listIds = [];

    private EntityManagerInterface $em;
    private AccessRequestListRepository $lists;
    private AccessRequestListItemRepository $items;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->lists = $container->get(AccessRequestListRepository::class);
        $this->items = $container->get(AccessRequestListItemRepository::class);
    }

    protected function tearDown(): void
    {
        if ($this->listIds) {
            $conn = $this->em->getConnection();
            $types = ['ids' => ArrayParameterType::STRING];
            $conn->executeStatement('DELETE FROM access_request_list_item WHERE list_id IN (:ids)', ['ids' => $this->listIds], $types);
            $conn->executeStatement('DELETE FROM access_request_list WHERE id IN (:ids)', ['ids' => $this->listIds], $types);
            $this->listIds = [];
        }

        parent::tearDown();
    }

    public function testListVisibility(): void
    {
        $w = $this->world();

        $visible = array_map(
            static fn (AccessRequestList $l) => $l->getName(),
            $this->lists->findVisibleToUser($w['ana']),
        );
        sort($visible);
        self::assertContains('ana-privada', $visible);
        self::assertContains('beto-compartida', $visible, 'a colleague\'s shared list is visible');
        self::assertNotContains('beto-privada', $visible, 'a colleague\'s private list is not');
        self::assertNotContains('carla-privada', $visible, 'a list of another organization/user is not');

        self::assertNotNull($this->lists->findOneVisibleToUser($w['anaList']->getId(), $w['ana']));
        self::assertNotNull($this->lists->findOneVisibleToUser($w['betoShared']->getId(), $w['ana']));
        self::assertNull($this->lists->findOneVisibleToUser($w['betoPrivate']->getId(), $w['ana']));
        self::assertNull($this->lists->findOneVisibleToUser($w['carlaList']->getId(), $w['ana']));
        self::assertNull($this->lists->findOneVisibleToUser(Uuid::v7(), $w['ana']), 'unknown id');
        // The OR in the visibility clause must not leak through the id filter.
        self::assertNull($this->lists->findOneVisibleToUser($w['carlaList']->getId(), $w['beto']));
    }

    public function testRequestsInAListAreFilteredByRequestVisibility(): void
    {
        $w = $this->world();

        // Ana sees, in the shared list: her own request + Beto's request shared
        // with the organization. Beto's personal request stays hidden.
        $titles = array_map(
            static fn (AccessRequest $r) => $r->getTitle(),
            $this->items->findVisibleRequests($w['betoShared'], $w['ana'], 1, 50),
        );
        self::assertSame(['ana-en-lista-de-beto', 'beto-compartida-con-org'], $titles, 'list order (position), personal request hidden');
        self::assertSame(2, $this->items->countVisibleRequests($w['betoShared'], $w['ana']));

        // Beto sees his two requests; Ana's personal request in his list is hidden from him.
        $betoView = array_map(
            static fn (AccessRequest $r) => $r->getTitle(),
            $this->items->findVisibleRequests($w['betoShared'], $w['beto'], 1, 50),
        );
        self::assertSame(['beto-compartida-con-org', 'beto-personal'], $betoView);
        self::assertSame(2, $this->items->countVisibleRequests($w['betoShared'], $w['beto']));
    }

    public function testPaginationFollowsListOrder(): void
    {
        $w = $this->world();

        $titles = static fn (array $page): array => array_map(static fn (AccessRequest $r) => $r->getTitle(), $page);

        self::assertSame(['ana-en-lista-de-beto'], $titles($this->items->findVisibleRequests($w['betoShared'], $w['ana'], 1, 1)));
        self::assertSame(['beto-compartida-con-org'], $titles($this->items->findVisibleRequests($w['betoShared'], $w['ana'], 2, 1)));
        self::assertSame([], $titles($this->items->findVisibleRequests($w['betoShared'], $w['ana'], 3, 1)));
    }

    public function testCountsPerList(): void
    {
        $w = $this->world();

        $counts = $this->items->countVisibleRequestsByLists(
            $this->lists->findVisibleToUser($w['ana']),
            $w['ana'],
        );

        self::assertSame(1, $counts[$w['anaList']->getId()->toRfc4122()]);
        self::assertSame(2, $counts[$w['betoShared']->getId()->toRfc4122()]);
        self::assertSame([], $this->items->countVisibleRequestsByLists([], $w['ana']));
    }

    /**
     * Ana and Beto belong to one organization; Carla belongs to none.
     *
     * @return array<string, mixed>
     */
    private function world(): array
    {
        $org = new Organization();
        $org->setName('Org lista ' . bin2hex(random_bytes(3)));
        $this->em->persist($org);
        $this->em->flush();
        $this->trackFixtureOrg($org->getId()->toRfc4122());

        $ana = $this->user('ana', $org);
        $beto = $this->user('beto', $org);
        $carla = $this->user('carla', null);

        $anaOwn = $this->request($ana, 'ana-en-lista-de-beto', false);
        $betoShared = $this->request($beto, 'beto-compartida-con-org', true, $org);
        $betoPersonal = $this->request($beto, 'beto-personal', false, $org);
        $carlaOwn = $this->request($carla, 'carla', false);

        $anaList = $this->list('ana-privada', $ana, AccessRequestList::VISIBILITY_PRIVATE, null, [$anaOwn]);
        $betoSharedList = $this->list('beto-compartida', $beto, AccessRequestList::VISIBILITY_SHARED, $org, [$anaOwn, $betoShared, $betoPersonal]);
        $betoPrivateList = $this->list('beto-privada', $beto, AccessRequestList::VISIBILITY_PRIVATE, null, [$betoShared]);
        $carlaList = $this->list('carla-privada', $carla, AccessRequestList::VISIBILITY_PRIVATE, null, [$carlaOwn]);

        $this->em->clear();

        // Re-read the actors so the repositories work on managed, fresh entities.
        return [
            'ana' => $this->em->find(User::class, $ana->getId()),
            'beto' => $this->em->find(User::class, $beto->getId()),
            'anaList' => $this->em->find(AccessRequestList::class, $anaList->getId()),
            'betoShared' => $this->em->find(AccessRequestList::class, $betoSharedList->getId()),
            'betoPrivate' => $this->em->find(AccessRequestList::class, $betoPrivateList->getId()),
            'carlaList' => $this->em->find(AccessRequestList::class, $carlaList->getId()),
        ];
    }

    private function user(string $name, ?Organization $org): User
    {
        $user = new User();
        $user->setEmail('lists-' . $name . '+' . bin2hex(random_bytes(4)) . '@example.com');
        $user->setPassword('x');
        $user->setFirstName($name);
        $user->setLastName('Lists');
        if (null !== $org) {
            $user->setOrganization($org);
        }
        $this->em->persist($user);
        $this->em->flush();
        $this->trackFixtureUser($user->getId()->toRfc4122());

        return $user;
    }

    private function request(User $owner, string $title, bool $shared, ?Organization $org = null): AccessRequest
    {
        $body = new PublicBody();
        $body->setName('Organismo listas');
        $this->em->persist($body);
        $this->trackFixtureBody($body->getId()->toRfc4122());

        $law = new ApplicableLaw();
        $law->setName('Ley 19/2013');
        $law->setShortCode('LTBG');
        $this->em->persist($law);
        $this->trackFixtureLaw($law->getId()->toRfc4122());

        $request = new AccessRequest();
        $request->setUser($owner);
        $request->setPublicBody($body);
        $request->setApplicableLaw($law);
        $request->setTitle($title);
        $request->setDescription('Fixture');
        $request->setSentAt(new \DateTimeImmutable('-1 month'));
        $request->setDeadlineAt(new \DateTimeImmutable('+1 month'));
        if (null !== $org) {
            $request->setOrganization($org);
        }
        $request->setSharedWithOrganization($shared);
        $this->em->persist($request);
        $this->em->flush();
        $this->trackFixtureRequest($request->getId()->toRfc4122());

        return $request;
    }

    /** @param list<AccessRequest> $requests in list order */
    private function list(string $name, User $owner, string $visibility, ?Organization $org, array $requests): AccessRequestList
    {
        $list = (new AccessRequestList())->setName($name)->setUser($owner)->setVisibility($visibility)->setOrganization($org);
        $this->em->persist($list);
        foreach ($requests as $position => $request) {
            $item = (new AccessRequestListItem())->setAccessRequest($request)->setPosition($position);
            $list->addItem($item);
            $this->em->persist($item);
        }
        $this->em->flush();
        $this->listIds[] = $list->getId()->toRfc4122();

        return $list;
    }
}
