<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Stijnhau\ModerationBundle\Model\AbstractAbuseFlag;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;

/**
 * The abuse flags, for the app's own flag repository to extend. Every query
 * has the flag aliased `f`.
 *
 * @template T of AbstractAbuseFlag
 *
 * @extends ServiceEntityRepository<T>
 */
abstract class AbstractAbuseFlagRepository extends ServiceEntityRepository
{
    /** What still needs a look on top, newest first, with the users a list shows already loaded. */
    public function queryOpenFirst(): QueryBuilder
    {
        return $this->createQueryBuilder('f')
            ->addSelect('flaggedUser', 'reviewedBy')
            ->join('f.flaggedUser', 'flaggedUser')
            ->leftJoin('f.reviewedBy', 'reviewedBy')
            ->orderBy('CASE WHEN f.reviewedAt IS NULL THEN 0 ELSE 1 END', 'ASC')
            ->addOrderBy('f.createdAt', 'DESC')
            ->addOrderBy('f.id', 'DESC');
    }

    /**
     * @return list<T> newest first
     */
    public function findOpen(int $limit = 50): array
    {
        return $this->queryOpenFirst()->andWhere('f.reviewedAt IS NULL')->setMaxResults($limit)->getQuery()->getResult();
    }

    public function countOpen(): int
    {
        return $this->count(['reviewedAt' => null]);
    }

    /**
     * @return T|null
     */
    public function findOpenFor(ModeratableUserInterface $user): ?AbstractAbuseFlag
    {
        return $this->findOneBy(['flaggedUser' => $user, 'reviewedAt' => null]);
    }

    /**
     * Which of these users already have an open flag, in one query: a shared
     * address can put thousands of accounts together.
     *
     * @param list<ModeratableUserInterface> $users
     *
     * @return list<int> their ids
     */
    public function findUserIdsWithOpenFlag(array $users): array
    {
        if ([] === $users) {
            return [];
        }

        return array_map('intval', $this->createQueryBuilder('f')
            ->select('IDENTITY(f.flaggedUser)')
            ->andWhere('f.flaggedUser IN (:users)', 'f.reviewedAt IS NULL')
            ->setParameter('users', $users)
            ->getQuery()
            ->getSingleColumnResult());
    }
}
