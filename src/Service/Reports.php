<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Stijnhau\ModerationBundle\Exception\ModerationException;
use Stijnhau\ModerationBundle\Model\AbstractReport;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Submitting and closing reports, with the rules from
 * `stijnhau_moderation.reports`. Refusals are ModerationExceptions.
 *
 * Whether the reporter may see what they report is for the app to check.
 */
final class Reports
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly int $detailsMin,
        private readonly int $detailsMax,
        private readonly bool $oneOpenPerUser,
        private readonly ?RateLimiterFactoryInterface $limiter = null,
        private readonly ?AbuseFlags $abuseFlags = null,
    ) {
    }

    /**
     * The limiter is asked last: a report refused for another reason doesn't
     * use any of the allowance. With abuse flags on, the reported user is
     * flagged when this makes it a pattern.
     *
     * @param bool $flush false: only persisted, for the caller to flush with its own change
     *                    (and then to call AbuseFlags::checkReports())
     *
     * @throws ModerationException
     */
    public function submit(AbstractReport $report, bool $flush = true): void
    {
        $reporter = $report->getReporter();
        $reported = $report->getReportedUser();
        if ($reporter === $reported || (null !== $reporter->getId() && $reporter->getId() === $reported->getId())) {
            throw new ModerationException('error.report_self');
        }

        $length = mb_strlen((string) $report->getDetails());
        if ($length < $this->detailsMin) {
            throw new ModerationException('error.report_details_too_short', ['%min%' => $this->detailsMin]);
        }
        if ($length > $this->detailsMax) {
            throw new ModerationException('error.report_details_too_long', ['%max%' => $this->detailsMax]);
        }

        if ($this->oneOpenPerUser && null !== $this->entityManager->getRepository($report::class)->findOneBy(['reporter' => $reporter, 'reportedUser' => $reported, 'resolvedAt' => null])) {
            throw new ModerationException('error.report_already_open', ['%name%' => $reported->getModerationName()]);
        }

        if (null !== $this->limiter && !$this->limiter->create((string) $reporter->getId())->consume()->isAccepted()) {
            throw new ModerationException('error.report_too_many');
        }

        $this->entityManager->persist($report);
        if ($flush) {
            $this->entityManager->flush();
            $this->abuseFlags?->checkReports($report);
        }
    }

    /**
     * @param \BackedEnum|string $resolution AbstractReport::RESOLVED, ::DISMISSED or the app's own
     * @param bool               $flush      false: for the caller to flush with its own change
     *
     * @throws ModerationException
     */
    public function close(AbstractReport $report, ModeratableUserInterface $admin, \BackedEnum|string $resolution = AbstractReport::RESOLVED, ?string $note = null, bool $flush = true): void
    {
        if (!$report->isOpen()) {
            throw new ModerationException('error.report_closed');
        }
        if (mb_strlen(trim((string) $note)) > $this->detailsMax) {
            throw new ModerationException('error.report_note_too_long', ['%max%' => $this->detailsMax]);
        }

        $report->close($resolution, $admin, $note, $this->clock->now());
        if ($flush) {
            $this->entityManager->flush();
        }
    }
}
