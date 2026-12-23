<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Stijnhau\ModerationBundle\Exception\ModerationException;
use Stijnhau\ModerationBundle\Model\AbstractAbuseFlag;
use Stijnhau\ModerationBundle\Model\AbstractReport;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Stijnhau\ModerationBundle\Repository\AbstractAbuseFlagRepository;
use Stijnhau\ModerationBundle\Repository\AbstractReportRepository;

/**
 * Points admins at users worth a look, with the thresholds from
 * `stijnhau_moderation.abuse_flags`. Reports checks for repeated reports by
 * itself; the app calls the rest. A user has at most one open flag: a second
 * one says nothing new until an admin has looked at the first.
 */
final class AbuseFlags
{
    /**
     * @param class-string<AbstractAbuseFlag> $flagClass
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly string $flagClass,
        private readonly bool $checkReports = true,
        private readonly int $minReports = 3,
        private readonly int $minReporters = 2,
        private readonly int $days = 7,
        private readonly int $minAccounts = 3,
    ) {
    }

    /**
     * Flags the reported user when enough people reported them lately.
     * Reports::submit() calls this, unless it was told not to flush: then
     * the app does, after its own flush.
     */
    public function checkReports(AbstractReport $report): ?AbstractAbuseFlag
    {
        if (!$this->checkReports) {
            return null;
        }
        $reports = $this->entityManager->getRepository($report::class);
        if (!$reports instanceof AbstractReportRepository) {
            throw new \LogicException(\sprintf('The repository of %s must extend %s for stijnhau_moderation.abuse_flags.repeated_reports.', $report::class, AbstractReportRepository::class));
        }

        $user = $report->getReportedUser();
        $stats = $reports->countOpenAgainst($user, $this->clock->now()->modify(\sprintf('-%d days', $this->days)));
        if ($stats['count'] < $this->minReports || $stats['reporters'] < $this->minReporters) {
            return null;
        }

        return $this->raise($user, AbstractAbuseFlag::REPEATED_REPORTS, $stats + ['days' => $this->days]);
    }

    /**
     * Flags every one of these accounts, if there are enough of them: an
     * admin needs to see the whole group. How they were linked - an address,
     * a device - is up to the app.
     *
     * @param list<ModeratableUserInterface> $users
     *
     * @return int how many were flagged now
     */
    public function checkLinkedAccounts(array $users): int
    {
        if (\count($users) < $this->minAccounts) {
            return 0;
        }

        $details = ['count' => \count($users), 'accounts' => array_map(static fn (ModeratableUserInterface $user) => $user->getModerationName(), $users)];
        $flagged = array_flip($this->flags()->findUserIdsWithOpenFlag($users));
        $new = array_filter($users, static fn (ModeratableUserInterface $user) => !isset($flagged[$user->getId()]));
        foreach ($new as $user) {
            $this->entityManager->persist(new ($this->flagClass)($user, AbstractAbuseFlag::MULTI_ACCOUNTING, $details, $this->clock->now()));
        }
        $this->entityManager->flush();

        return \count($new);
    }

    /**
     * For a pattern the app looks for itself.
     *
     * @param array<string, mixed> $details see AbstractAbuseFlag
     *
     * @return AbstractAbuseFlag|null null if the user already has an open flag
     */
    public function raise(ModeratableUserInterface $user, \BackedEnum|string $reason, array $details = []): ?AbstractAbuseFlag
    {
        if (null !== $this->flags()->findOpenFor($user)) {
            return null;
        }

        $flag = new ($this->flagClass)($user, $reason, $details, $this->clock->now());
        $this->entityManager->persist($flag);
        $this->entityManager->flush();

        return $flag;
    }

    /**
     * An admin has looked at it.
     *
     * @param bool $flush false: for the caller to flush with its own change
     *
     * @throws ModerationException
     */
    public function dismiss(AbstractAbuseFlag $flag, ModeratableUserInterface $admin, bool $flush = true): void
    {
        if (!$flag->isOpen()) {
            throw new ModerationException('error.flag_dismissed');
        }

        $flag->dismiss($admin, $this->clock->now());
        if ($flush) {
            $this->entityManager->flush();
        }
    }

    private function flags(): AbstractAbuseFlagRepository
    {
        $flags = $this->entityManager->getRepository($this->flagClass);
        if (!$flags instanceof AbstractAbuseFlagRepository) {
            throw new \LogicException(\sprintf('The repository of %s must extend %s.', $this->flagClass, AbstractAbuseFlagRepository::class));
        }

        return $flags;
    }
}
