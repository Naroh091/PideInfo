<?php

namespace App\Repository;

use App\Entity\AccessRequest;
use App\Entity\AccessRequestList;
use App\Entity\AccessRequestListItem;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<AccessRequestListItem>
 */
class AccessRequestListItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccessRequestListItem::class);
    }

    public function findByListAndAccessRequest(Uuid $listId, Uuid $accessRequestId): ?AccessRequestListItem
    {
        return $this->createQueryBuilder('li')
            ->where('li.list = :listId')
            ->andWhere('li.accessRequest = :requestId')
            ->setParameter('listId', $listId)
            ->setParameter('requestId', $accessRequestId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findMaxPosition(AccessRequestList $list): int
    {
        $result = $this->createQueryBuilder('li')
            ->select('MAX(li.position)')
            ->where('li.list = :list')
            ->setParameter('list', $list)
            ->getQuery()
            ->getSingleScalarResult();

        return $result !== null ? (int) $result : -1;
    }

    /**
     * Number of requests per list that the user is allowed to see (own
     * requests, or requests explicitly shared with their organization).
     *
     * @param AccessRequestList[] $lists
     *
     * @return array<string, int> list id (RFC 4122) => count; lists with no visible request are absent
     */
    public function countVisibleRequestsByLists(array $lists, User $user): array
    {
        if ([] === $lists) {
            return [];
        }

        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(li.list) AS listId', 'COUNT(li.id) AS total')
            ->from(AccessRequestListItem::class, 'li')
            ->join('li.accessRequest', 'ar')
            ->join('ar.user', 'u')
            ->where('li.list IN (:lists)')
            ->setParameter(
                'lists',
                array_map(static fn (AccessRequestList $l) => $l->getId()->toRfc4122(), $lists),
                ArrayParameterType::STRING,
            )
            ->groupBy('li.list');
        $this->restrictToVisibleRequests($qb, $user);

        $counts = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $counts[(string) $row['listId']] = (int) $row['total'];
        }

        return $counts;
    }

    public function countVisibleRequests(AccessRequestList $list, User $user): int
    {
        $qb = $this->visibleRequestsQueryBuilder($list, $user)->select('COUNT(ar.id)');

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * A page of the requests of a list, in list order, limited to those the
     * user is allowed to see.
     *
     * @return AccessRequest[]
     */
    public function findVisibleRequests(AccessRequestList $list, User $user, int $page, int $limit): array
    {
        return $this->visibleRequestsQueryBuilder($list, $user)
            ->select('ar', 'pb', 'law', 'c')
            ->join('ar.publicBody', 'pb')
            ->join('ar.applicableLaw', 'law')
            ->leftJoin('ar.complaint', 'c')
            ->orderBy('li.position', 'ASC')
            ->addOrderBy('li.addedAt', 'ASC')
            ->addOrderBy('ar.id', 'ASC')
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    private function visibleRequestsQueryBuilder(AccessRequestList $list, User $user): QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->from(AccessRequest::class, 'ar')
            ->join('ar.listItems', 'li')
            ->join('ar.user', 'u')
            ->where('li.list = :list')
            ->setParameter('list', $list->getId(), UuidType::NAME);
        $this->restrictToVisibleRequests($qb, $user);

        return $qb;
    }

    /**
     * Same rule as AccessRequestRepository::createQueryBuilderForUser(): the
     * user's own requests, plus those explicitly shared with their
     * organization. Expects the aliases `ar` (AccessRequest) and `u` (its user).
     */
    private function restrictToVisibleRequests(QueryBuilder $qb, User $user): void
    {
        $visible = $qb->expr()->orX('u.email = :viewerEmail');
        $qb->setParameter('viewerEmail', $user->getEmail());

        if (null !== $user->getOrganization()) {
            $visible->add('ar.organization = :viewerOrganization AND ar.sharedWithOrganization = :shared');
            $qb->setParameter('viewerOrganization', $user->getOrganization())
               ->setParameter('shared', true);
        }

        $qb->andWhere($visible);
    }
}
