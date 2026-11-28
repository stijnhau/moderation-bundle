<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Query;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Stijnhau\ModerationBundle\Model\AbstractAuditLogEntry;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;

/**
 * The audit log, newest first, a page at a time - optionally only some
 * actions, or only what was done to one user. query() returns the
 * QueryBuilder (entry aliased `e`) for any other narrowing before page().
 */
final class AuditLogReader
{
    /**
     * @param class-string<AbstractAuditLogEntry> $entryClass
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $entryClass,
        private readonly int $perPage,
    ) {
    }

    /**
     * @param list<\BackedEnum|string> $actions empty: every action
     */
    public function query(array $actions = [], ?ModeratableUserInterface $subjectUser = null): QueryBuilder
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from($this->entryClass, 'e')
            ->orderBy('e.createdAt', 'DESC')
            ->addOrderBy('e.id', 'DESC');
        if ([] !== $actions) {
            $queryBuilder->andWhere('e.action IN (:actions)')
                ->setParameter('actions', array_map(static fn (\BackedEnum|string $a) => $a instanceof \BackedEnum ? (string) $a->value : $a, $actions));
        }
        if (null !== $subjectUser) {
            $queryBuilder->andWhere('e.subjectUser = :subjectUser')->setParameter('subjectUser', $subjectUser);
        }

        return $queryBuilder;
    }

    /**
     * @return Page<AbstractAuditLogEntry>
     */
    public function page(QueryBuilder $queryBuilder, int $requestedPage, ?int $perPage = null): Page
    {
        $perPage ??= $this->perPage;
        $total = \count(new Paginator(clone $queryBuilder, fetchJoinCollection: false));
        $page = Page::clamp($requestedPage, $total, $perPage);
        $queryBuilder->setFirstResult(($page - 1) * $perPage)->setMaxResults($perPage);

        return new Page(iterator_to_array(new Paginator($queryBuilder, fetchJoinCollection: false), false), $page, Page::lastPage($total, $perPage), $total);
    }

    /**
     * @param list<\BackedEnum|string> $actions
     *
     * @return Page<AbstractAuditLogEntry>
     */
    public function latest(int $page = 1, array $actions = [], ?ModeratableUserInterface $subjectUser = null): Page
    {
        return $this->page($this->query($actions, $subjectUser), $page);
    }
}
