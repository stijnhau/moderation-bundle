<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Stijnhau\ModerationBundle\Event\UserModeratedEvent;
use Stijnhau\ModerationBundle\Exception\ModerationException;
use Stijnhau\ModerationBundle\Model\AbstractAuditLogEntry;
use Stijnhau\ModerationBundle\Query\AuditLogReader;
use Stijnhau\ModerationBundle\Security\BannedUserChecker;
use Stijnhau\ModerationBundle\Service\AuditLog;
use Stijnhau\ModerationBundle\Service\Moderation;
use Stijnhau\ModerationBundle\Tests\App\Entity\User;
use Stijnhau\ModerationBundle\Tests\App\TestKernel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

final class ModerationTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    public function testATemporaryBanIsLoggedAndEnds(): void
    {
        [$admin, $troll] = $this->users();
        $events = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(UserModeratedEvent::class, function (UserModeratedEvent $e) use (&$events): void {
            $events[] = $e->action;
        });

        $this->moderation()->ban($admin, $troll, new \DateTimeImmutable('2026-01-08 12:00'), '  Spam  ');

        self::assertTrue($troll->isBanned($this->clock()->now()));
        self::assertSame('Spam', $troll->getBanReason());
        self::assertSame(['banned'], $events);
        $entry = $this->reader()->latest()->items[0];
        self::assertSame('user.banned', $entry->getAction(), 'Renamed in the actions config.');
        self::assertSame($admin, $entry->getActor());
        self::assertSame($troll, $entry->getSubjectUser());
        self::assertSame('troll (#2)', $entry->getSubject());
        self::assertSame(['until' => '2026-01-08T12:00:00+00:00', 'reason' => 'Spam'], $entry->getDetails());

        $this->clock()->modify('+8 days');
        self::assertFalse($troll->isBanned($this->clock()->now()));
    }

    public function testTheRulesRefuseBadActions(): void
    {
        [$admin, $troll, $otherAdmin] = $this->users();
        $refused = [
            'error.cannot_target_self' => fn () => $this->moderation()->ban($admin, $admin, null, 'x'),
            'error.cannot_target_admin' => fn () => $this->moderation()->mute($admin, $otherAdmin, new \DateTimeImmutable('+1 day'), 'x'),
            'error.reason_required' => fn () => $this->moderation()->ban($admin, $troll, null, ' '),
            'error.end_in_past' => fn () => $this->moderation()->mute($admin, $troll, new \DateTimeImmutable('2025-12-31'), 'x'),
            'error.not_banned' => fn () => $this->moderation()->unban($admin, $troll, 'x'),
            'error.already_admin' => fn () => $this->moderation()->grantAdmin($admin, $otherAdmin, 'x'),
            'error.cannot_revoke_self' => fn () => $this->moderation()->revokeAdmin($admin, $admin, 'x'),
        ];
        foreach ($refused as $key => $attempt) {
            try {
                $attempt();
                self::fail('Expected '.$key);
            } catch (ModerationException $e) {
                self::assertSame($key, $e->getKey());
            }
        }
        self::assertSame(0, $this->reader()->latest()->totalItems);
    }

    public function testMutesBlockWritingAndAdminRolesChange(): void
    {
        [$admin, $troll] = $this->users();
        $this->moderation()->mute($admin, $troll, new \DateTimeImmutable('2026-01-02 12:00'), 'Cool off');

        try {
            $this->moderation()->assertNotMuted($troll);
            self::fail('Muted users may not write.');
        } catch (ModerationException $e) {
            self::assertSame(['%until%' => '2026-01-02 12:00', '%reason%' => 'Cool off'], $e->getParameters());
        }

        $this->moderation()->unmute($admin, $troll, 'Fine now');
        $this->moderation()->assertNotMuted($troll);
        $this->moderation()->grantAdmin($admin, $troll, 'Helper');
        self::assertTrue($troll->isAdmin());
        $this->moderation()->revokeAdmin($admin, $troll, 'Done');

        self::assertSame(['admin_revoked', 'admin_granted', 'unmuted', 'muted'], array_map(static fn (AbstractAuditLogEntry $e) => $e->getAction(), $this->reader()->latest(subjectUser: $troll)->items));
        self::assertSame(['muted'], array_map(static fn (AbstractAuditLogEntry $e) => $e->getAction(), $this->reader()->latest(actions: ['muted'])->items));
    }

    public function testTheAppRecordsItsOwnActionsToo(): void
    {
        [$admin] = $this->users();
        self::getContainer()->get('test.'.AuditLog::class)->record('world.deleted', $admin, 'World 2 (#5)', ['players' => 3]);
        self::getContainer()->get('test.'.AuditLog::class)->record('user.abandoned', null, 'quiet (#9)');

        [$system, $world] = $this->reader()->latest()->items;
        self::assertSame('players: 3', AuditLog::summarize($world->getDetails()));
        self::assertSame('Old free text', AuditLog::summarize(['note' => 'Old free text']));
        self::assertNull($system->getActor());
        self::assertSame(['world.deleted', 'World 2 (#5)', ['players' => 3]], [$world->getAction(), $world->getSubject(), $world->getDetails()]);
    }

    public function testABannedUserCannotLogInAndIsThrownOutOfAnOpenSession(): void
    {
        [$admin, $troll] = $this->users();
        $this->client->loginUser($troll);
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();

        $this->moderation()->ban($admin, $troll, new \DateTimeImmutable('2026-01-03 09:00'), 'Cheating');

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
        self::assertSame(['Your account has been banned until 2026-01-03 09:00: Cheating'], $this->client->getRequest()->getSession()->getFlashBag()->peek('error'));
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful('Logged out now: an anonymous visitor.');

        $this->expectException(CustomUserMessageAccountStatusException::class);
        self::getContainer()->get('test.'.BannedUserChecker::class)->checkPreAuth($troll);
    }

    /**
     * @return list<User>
     */
    private function users(): array
    {
        $users = [new User('admin', true), new User('troll'), new User('other admin', true)];
        array_walk($users, $this->em->persist(...));
        $this->em->flush();

        return $users;
    }

    private function moderation(): Moderation
    {
        return self::getContainer()->get('test.'.Moderation::class);
    }

    private function reader(): AuditLogReader
    {
        return self::getContainer()->get('test.'.AuditLogReader::class);
    }

    private function clock(): MockClock
    {
        return self::getContainer()->get('clock');
    }
}
