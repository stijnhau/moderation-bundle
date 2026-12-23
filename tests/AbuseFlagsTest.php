<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Stijnhau\ModerationBundle\Exception\ModerationException;
use Stijnhau\ModerationBundle\Service\AbuseFlags;
use Stijnhau\ModerationBundle\Service\Reports;
use Stijnhau\ModerationBundle\Tests\App\Entity\AbuseFlag;
use Stijnhau\ModerationBundle\Tests\App\Entity\Report;
use Stijnhau\ModerationBundle\Tests\App\Entity\User;
use Stijnhau\ModerationBundle\Tests\App\ReportReason;
use Stijnhau\ModerationBundle\Tests\App\Repository\AbuseFlagRepository;
use Stijnhau\ModerationBundle\Tests\App\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class AbuseFlagsTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private User $admin;
    private User $troll;

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->admin = $this->user('admin');
        $this->troll = $this->user('troll');
    }

    public function testSeveralReportsFromSeveralPeopleRaiseOneFlag(): void
    {
        $this->report('anna');
        $this->report('ben');
        self::assertSame(0, $this->repository()->countOpen());
        $this->report('cleo');
        $this->report('dirk');

        self::assertSame(1, $this->repository()->countOpen(), 'A second flag says nothing new.');
        $this->em->clear();
        [$flag] = $this->repository()->findOpen();
        self::assertSame('troll', $flag->getFlaggedUser()->getModerationName());
        self::assertSame(['repeated_reports', ['count' => 3, 'reporters' => 3, 'days' => 7]], [$flag->getReason(), $flag->getDetails()]);
        $translator = self::getContainer()->get('translator');
        self::assertSame('3 open reports from 3 different players in the last 7 days.', $flag->trans($translator, 'en'));
        self::assertStringContainsString('3 openstaande meldingen', $flag->trans($translator, 'nl'));
        self::assertStringContainsString('3 signalements ouverts', $flag->trans($translator, 'fr'));
    }

    public function testOldAndClosedReportsDoNotCount(): void
    {
        $this->report('anna');
        $this->clock()->modify('+8 days');
        $this->reports()->close($this->report('ben'), $this->admin);
        $this->report('cleo');
        $this->report('dirk');
        self::assertSame(0, $this->repository()->countOpen());
    }

    public function testOnePersonsReportsAreAGrudgeNotAPattern(): void
    {
        $anna = $this->user('anna');
        foreach (range(1, 5) as $i) {
            $this->em->persist($report = new Report($anna, $this->troll, ReportReason::Abuse, 'Something', $this->clock()->now()));
        }
        $this->em->flush();
        self::assertNull($this->flags()->checkReports($report));

        $this->report('ben');
        self::assertSame(1, $this->repository()->countOpen());
    }

    public function testAFlagIsDismissedOnceAndANewOneCanFollow(): void
    {
        $flag = $this->flags()->raise($this->troll, 'own_reason', ['note' => 'Sold 50 cars to one buyer.']);
        self::assertSame('Sold 50 cars to one buyer.', $flag->trans(self::getContainer()->get('translator')));
        self::assertNull($this->flags()->raise($this->troll, 'own_reason'));
        self::assertSame($flag, $this->repository()->findOpenFor($this->troll));

        $this->flags()->dismiss($flag, $this->admin);
        $this->em->clear();
        $flag = $this->repository()->find($flag->getId());
        self::assertFalse($flag->isOpen());
        self::assertSame(['admin', '2026-01-01 12:00'], [$flag->getReviewedBy()->getModerationName(), $flag->getReviewedAt()->format('Y-m-d H:i')]);

        try {
            $this->flags()->dismiss($flag, $this->em->find(User::class, $this->admin->getId()));
            self::fail('Dismissed once.');
        } catch (ModerationException $e) {
            self::assertSame('error.flag_dismissed', $e->getKey());
        }

        $this->clock()->modify('-1 day');
        $new = $this->flags()->raise($this->em->find(User::class, $this->troll->getId()), 'own_reason');
        self::assertSame([$new, $flag], $this->repository()->queryOpenFirst()->getQuery()->getResult(), 'Open first, even when older.');
    }

    public function testLinkedAccountsAreAllFlaggedExceptWhoAlreadyIs(): void
    {
        $a = $this->user('a');
        $b = $this->user('b');
        self::assertSame(0, $this->flags()->checkLinkedAccounts([$a, $b]), 'Two can be a household.');

        $this->flags()->raise($a, 'own_reason');
        self::assertSame(2, $this->flags()->checkLinkedAccounts([$a, $b, $this->troll]));
        self::assertSame(3, $this->repository()->countOpen());
        self::assertSame('3 accounts that seem to belong together: a, b, troll.', $this->repository()->findOpenFor($b)->trans(self::getContainer()->get('translator'), 'en'));
        self::assertSame([], $this->repository()->findUserIdsWithOpenFlag([]));
    }

    public function testRepeatedReportsCanBeTurnedOff(): void
    {
        foreach (['anna', 'ben', 'cleo'] as $name) {
            $this->em->persist($report = new Report($this->user($name), $this->troll, ReportReason::Abuse, 'Something', $this->clock()->now()));
        }
        $this->em->flush();
        self::assertNull((new AbuseFlags($this->em, $this->clock(), AbuseFlag::class, checkReports: false))->checkReports($report));
        self::assertNotNull($this->flags()->checkReports($report));
    }

    private function report(string $reporter): Report
    {
        $report = new Report($this->user($reporter), $this->troll, ReportReason::Abuse, 'Something bad', $this->clock()->now());
        $this->reports()->submit($report);

        return $report;
    }

    private function user(string $name): User
    {
        $this->em->persist($user = new User($name, 'admin' === $name));
        $this->em->flush();

        return $user;
    }

    private function flags(): AbuseFlags
    {
        return self::getContainer()->get('test.'.AbuseFlags::class);
    }

    private function reports(): Reports
    {
        return self::getContainer()->get('test.'.Reports::class);
    }

    private function repository(): AbuseFlagRepository
    {
        return self::getContainer()->get(AbuseFlagRepository::class);
    }

    private function clock(): MockClock
    {
        return self::getContainer()->get('clock');
    }
}
