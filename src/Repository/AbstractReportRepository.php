<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Stijnhau\ModerationBundle\Model\AbstractReport;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;

/**
 * The report queue, for the app's own report repository to extend. Every
 * query has the report aliased `r`.
 *
 * @template T of AbstractReport
 *
 * @extends ServiceEntityRepository<T>
 */
abstract class AbstractReportRepository extends ServiceEntityRepository
{
    /** Newest first, with the users a list shows already loaded. */
    public function queryNewestFirst(): QueryBuilder
    {
        return $this->createQueryBuilder('r')
            ->addSelect('reporter', 'reportedUser', 'resolvedBy')
            ->join('r.reporter', 'reporter')
            ->join('r.reportedUser', 'reportedUser')
            ->leftJoin('r.resolvedBy', 'resolvedBy')
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC');
    }

    /** The same, with what still needs a decision on top. */
    public function queryOpenFirst(): QueryBuilder
    {
        return $this->queryNewestFirst()
            ->orderBy('CASE WHEN r.resolvedAt IS NULL THEN 0 ELSE 1 END', 'ASC')
            ->addOrderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC');
    }

    public function countOpen(): int
    {
        return $this->count(['resolvedAt' => null]);
    }

    /**
     * @return list<T> newest first
     */
    public function findAgainst(ModeratableUserInterface $user, int $limit = 50): array
    {
        return $this->queryNewestFirst()
            ->andWhere('r.reportedUser = :user')
            ->setParameter('user', $user)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<T> newest first
     */
    public function findByReporter(ModeratableUserInterface $reporter): array
    {
        return $this->queryNewestFirst()
            ->andWhere('r.reporter = :reporter')
            ->setParameter('reporter', $reporter)
            ->getQuery()
            ->getResult();
    }

    /**
     * How many open reports a user got since then, and from how many
     * different people: many from one person is a grudge, not a pattern.
     *
     * @return array{count: int, reporters: int}
     */
    public function countOpenAgainst(ModeratableUserInterface $user, \DateTimeImmutable $since): array
    {
        $row = $this->createQueryBuilder('r')
            ->select('COUNT(r.id) AS total', 'COUNT(DISTINCT IDENTITY(r.reporter)) AS reporters')
            ->andWhere('r.reportedUser = :user', 'r.resolvedAt IS NULL', 'r.createdAt >= :since')
            ->setParameter('user', $user)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleResult();

        return ['count' => (int) $row['total'], 'reporters' => (int) $row['reporters']];
    }
}
