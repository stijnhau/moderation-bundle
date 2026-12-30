<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestWith;
use Stijnhau\ModerationBundle\Event\UserModeratedEvent;
use Stijnhau\ModerationBundle\Tests\App\Entity\AuditLogEntry;
use Stijnhau\ModerationBundle\Tests\App\Entity\User;
use Stijnhau\ModerationBundle\Tests\App\TestKernel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class ImpersonationTest extends WebTestCase
{
    private const string URL = '/impersonate';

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
        foreach (['admin' => true, 'boss' => true, 'player' => false, 'other' => false, 'ghost' => false] as $name => $admin) {
            $this->em->persist(new User($name, $admin));
        }
        $this->em->flush();
        $this->em->clear();
    }

    public function testStartingAndStoppingAreLoggedUnderTheAdminsName(): void
    {
        $events = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(UserModeratedEvent::class, static function (UserModeratedEvent $e) use (&$events): void {
            $events[] = $e->action.' '.$e->admin->getModerationName().' '.$e->target->getModerationName();
        });
        $this->signIn('admin');

        $forms = $this->forms('player');
        self::assertNull($forms['exit']);
        $this->submit($forms['start']);
        self::assertResponseRedirects('/');
        self::assertSame(['impersonation_started by admin on player (#3)'], $this->log());

        $forms = $this->forms('player');
        self::assertSame('player', $forms['as']);
        self::assertNull($forms['start'], 'A player has nobody to impersonate.');
        $this->submit($forms['exit']);
        self::assertResponseRedirects('/login');
        self::assertSame('admin', $this->forms('player')['as']);
        self::assertSame(['impersonation_started by admin on player (#3)', 'impersonation_stopped by admin on player (#3)'], $this->log());
        self::assertSame(['impersonation_started admin player', 'impersonation_stopped admin player'], $events);
    }

    public function testLoggingOutEndsItToo(): void
    {
        $this->signIn('admin');
        $this->submit($this->forms('player')['start']);

        $this->client->request('GET', '/logout');

        self::assertSame(['impersonation_started by admin on player (#3)', 'impersonation_stopped by admin on player (#3)'], $this->log());
        self::assertNull($this->forms('player')['as']);
    }

    public function testAnOrdinaryLogoutIsNotLogged(): void
    {
        $this->signIn('admin');
        $this->client->request('GET', '/logout');

        self::assertSame([], $this->log());
    }

    #[TestWith(['admin', 'admin'])]
    #[TestWith(['admin', 'boss'])]
    #[TestWith(['admin', 'ghost'])]
    #[TestWith(['player', 'other'])]
    public function testWhoCannotBeImpersonated(string $by, string $target): void
    {
        $this->signIn($by);
        self::assertNull($this->forms($target)['start']);

        $this->submitTo($target);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($by, $this->forms($target)['as']);
        self::assertSame([], $this->log());
    }

    public function testABannedUserCannotBeImpersonated(): void
    {
        $this->user('player')->applyBan(null, 'Spam', new \DateTimeImmutable('2026-01-01'));
        $this->em->flush();
        $this->signIn('admin');

        self::assertNull($this->forms('player')['start']);
        $this->submitTo('player');
        self::assertResponseStatusCodeSame(403);
    }

    public function testALinkOrAForgedFormDoesNothing(): void
    {
        $this->signIn('admin');
        $this->client->request('GET', self::URL.'?_switch_user=player');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('GET', '/?_switch_user=player');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', self::URL, ['_switch_user' => 'player', '_csrf_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        self::assertSame('admin', $this->forms('player')['as']);
        self::assertSame([], $this->log());
    }

    public function testAnotherUserOnlyAfterStopping(): void
    {
        $this->signIn('admin');
        $this->submit($this->forms('player')['start']);

        $this->submitTo('other');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('player', $this->forms('other')['as']);
        self::assertCount(1, $this->log());
    }

    public function testNoLogNoSwitch(): void
    {
        $this->signIn('admin');
        $start = $this->forms('player')['start'];
        $this->em->getConnection()->executeStatement('DROP TABLE '.$this->em->getClassMetadata(AuditLogEntry::class)->getTableName());

        $this->submit($start);

        self::assertResponseStatusCodeSame(500);
        self::assertSame('admin', $this->forms('player')['as']);
    }

    private function signIn(string $name): void
    {
        $this->client->loginUser($this->user($name));
    }

    private function user(string $name): User
    {
        return $this->em->getRepository(User::class)->findOneBy(['name' => $name]) ?? throw new \LogicException($name);
    }

    /** @return array{as: ?string, start: ?array<string, mixed>, exit: ?array<string, mixed>} */
    private function forms(string $target): array
    {
        $this->client->request('GET', '/forms/'.$target);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** @param array{action: string, fields: array<string, string>} $form */
    private function submit(array $form): void
    {
        $this->client->request('POST', $form['action'], $form['fields']);
    }

    /** With a valid token, but for someone the form isn't offered for. */
    private function submitTo(string $target): void
    {
        $this->client->request('GET', '/token');
        $token = (string) $this->client->getResponse()->getContent();
        $this->client->request('POST', self::URL, ['_switch_user' => $target, '_csrf_token' => $token]);
    }

    /** @return list<string> */
    private function log(): array
    {
        return array_map(
            static fn (AuditLogEntry $e): string => $e->getAction().' by '.$e->getActor()?->getModerationName().' on '.$e->getSubject(),
            $this->em->getRepository(AuditLogEntry::class)->findBy([], ['id' => 'ASC']),
        );
    }
}
