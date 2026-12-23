<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Stijnhau\ModerationBundle\Exception\ModerationException;
use Stijnhau\ModerationBundle\Model\AbstractReport;
use Stijnhau\ModerationBundle\Service\Reports;
use Stijnhau\ModerationBundle\Tests\App\Entity\Report;
use Stijnhau\ModerationBundle\Tests\App\Entity\User;
use Stijnhau\ModerationBundle\Tests\App\ReportReason;
use Stijnhau\ModerationBundle\Tests\App\Repository\ReportRepository;
use Stijnhau\ModerationBundle\Tests\App\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class ReportsTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private User $admin;
    private User $troll;
    private User $anna;
    private User $ben;

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        foreach ([$this->admin = new User('admin', true), $this->troll = new User('troll'), $this->anna = new User('anna'), $this->ben = new User('ben')] as $user) {
            $this->em->persist($user);
        }
        $this->em->flush();
    }

    public function testAReportIsSubmittedAndClosedOnce(): void
    {
        $report = new Report($this->anna, $this->troll, ReportReason::Spam, '  Buy gold!  ', $this->clock()->now(), '<p>gold</p>', '/forum/1');
        $this->reports()->submit($report);
        $this->em->clear();

        $report = $this->repository()->find($report->getId());
        self::assertSame([ReportReason::Spam, 'Buy gold!', '<p>gold</p>', '/forum/1'], [$report->getReason(), $report->getDetails(), $report->getContentSnapshot(), $report->getContentUrl()]);
        self::assertTrue($report->isOpen());
        self::assertSame(1, $this->repository()->countOpen());

        $admin = $this->em->find(User::class, $this->admin->getId());
        $this->assertRefused('error.report_note_too_long', fn () => $this->reports()->close($report, $admin, note: str_repeat('x', 41)));
        self::assertTrue($report->isOpen());

        $this->clock()->modify('+1 hour');
        $this->reports()->close($report, $admin, AbstractReport::DISMISSED, ' ');
        $this->em->clear();

        $report = $this->repository()->find($report->getId());
        self::assertFalse($report->isOpen());
        self::assertSame(['dismissed', null, 'admin'], [$report->getResolution(), $report->getResolutionNote(), $report->getResolvedBy()->getModerationName()]);
        self::assertSame('2026-01-01 13:00', $report->getResolvedAt()->format('Y-m-d H:i'));
        self::assertSame(0, $this->repository()->countOpen());
        $this->assertRefused('error.report_closed', fn () => $this->reports()->close($report, $admin));
    }

    public function testTheRulesRefuseAReport(): void
    {
        $this->assertRefused('error.report_self', fn () => $this->report($this->anna, $this->anna));
        $this->assertRefused('error.report_details_too_short', fn () => $this->report($this->anna, $this->troll, ' abcd '));
        $this->assertRefused('error.report_details_too_long', fn () => $this->report($this->anna, $this->troll, str_repeat('é', 41)));

        $first = $this->report($this->anna, $this->troll, str_repeat('é', 40));
        $this->assertRefused('error.report_already_open', fn () => $this->report($this->anna, $this->troll));
        $this->reports()->close($first, $this->admin);
        $this->report($this->anna, $this->troll);
        self::assertSame(2, $this->repository()->count([]));
    }

    public function testTheLimiterCountsOnlyAcceptedReportsPerReporter(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->assertRefused('error.report_self', fn () => $this->report($this->anna, $this->anna));
        }
        $this->report($this->anna, $this->troll);
        $this->report($this->anna, $this->ben);
        $this->report($this->anna, $this->admin);
        $this->em->persist($other = new User('other'));
        $this->em->flush();
        $this->assertRefused('error.report_too_many', fn () => $this->report($this->anna, $other));
        $this->report($this->ben, $other);
    }

    public function testNothingIsSavedUntilTheAppFlushes(): void
    {
        $report = $this->report($this->anna, $this->troll);
        $this->reports()->close($report, $this->admin, 'removed', flush: false);
        $this->em->clear();

        self::assertTrue($this->repository()->find($report->getId())->isOpen());
    }

    public function testTheQueueAndTheLists(): void
    {
        $old = $this->report($this->anna, $this->troll);
        $this->clock()->modify('+3 days');
        $middle = $this->report($this->ben, $this->troll);
        $this->clock()->modify('+1 day');
        $new = $this->report($this->anna, $this->ben);
        $since = new \DateTimeImmutable('2026-01-01');

        self::assertSame(['count' => 2, 'reporters' => 2], $this->repository()->countOpenAgainst($this->troll, $since));
        self::assertSame(['count' => 1, 'reporters' => 1], $this->repository()->countOpenAgainst($this->troll, new \DateTimeImmutable('2026-01-03')));
        $this->reports()->close($new, $this->admin);
        $this->reports()->close($middle, $this->admin);
        self::assertSame(['count' => 1, 'reporters' => 1], $this->repository()->countOpenAgainst($this->troll, $since));

        self::assertSame([$new, $middle, $old], $this->repository()->queryNewestFirst()->getQuery()->getResult());
        self::assertSame([$old, $new, $middle], $this->repository()->queryOpenFirst()->getQuery()->getResult());
        self::assertSame([$middle, $old], $this->repository()->findAgainst($this->troll));
        self::assertSame([$middle], $this->repository()->findAgainst($this->troll, 1));
        self::assertSame([$new, $old], $this->repository()->findByReporter($this->anna));
    }

    public function testEveryRefusalHasATextInEveryLanguage(): void
    {
        $translator = self::getContainer()->get('translator');
        foreach (['report_self', 'report_details_too_short', 'report_details_too_long', 'report_already_open', 'report_too_many', 'report_closed', 'report_note_too_long'] as $key) {
            foreach (['en', 'nl', 'fr'] as $locale) {
                self::assertTrue($translator->getCatalogue($locale)->defines('error.'.$key, ModerationException::DOMAIN), $locale.' '.$key);
            }
        }
    }

    private function report(User $reporter, User $reported, ?string $details = 'Something bad'): Report
    {
        $report = new Report($reporter, $reported, ReportReason::Abuse, $details, $this->clock()->now());
        $this->reports()->submit($report);

        return $report;
    }

    private function assertRefused(string $key, callable $attempt): void
    {
        try {
            $attempt();
        } catch (ModerationException $e) {
            self::assertSame($key, $e->getKey());

            return;
        }
        self::fail('Expected '.$key);
    }

    private function reports(): Reports
    {
        return self::getContainer()->get('test.'.Reports::class);
    }

    private function repository(): ReportRepository
    {
        return self::getContainer()->get(ReportRepository::class);
    }

    private function clock(): MockClock
    {
        return self::getContainer()->get('clock');
    }
}
