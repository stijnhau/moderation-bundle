<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Stijnhau\ModerationBundle\Event\UserModeratedEvent;
use Stijnhau\ModerationBundle\Exception\ModerationException;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;

/**
 * The admin's user actions - ban, unban, mute, unmute, grant and revoke
 * admin - with every rule each has to pass, each saved together with its
 * audit log entry (when an audit log is configured). Refusals are
 * ModerationExceptions.
 *
 * Rules: never yourself; never another admin (`protect_admins`); a reason
 * where `require_reason` asks for one; a ban/mute's end in the future; and no
 * unbanning someone who isn't banned and the like.
 */
final class Moderation
{
    public const string BANNED = 'banned';
    public const string UNBANNED = 'unbanned';
    public const string MUTED = 'muted';
    public const string UNMUTED = 'unmuted';
    public const string ADMIN_GRANTED = 'admin_granted';
    public const string ADMIN_REVOKED = 'admin_revoked';
    public const string IMPERSONATION_STARTED = 'impersonation_started';
    public const string IMPERSONATION_STOPPED = 'impersonation_stopped';

    /**
     * @param array<string, string> $actionNames    Moderation::* => what the audit log calls it
     * @param list<string>          $reasonRequired the Moderation::* actions that need a reason
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly ?AuditLog $auditLog,
        private readonly array $actionNames,
        private readonly array $reasonRequired,
        private readonly bool $protectAdmins,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    /**
     * Null $until: for good. Banning someone already banned replaces the ban.
     *
     * @param array<string, mixed> $details extra audit log details
     *
     * @throws ModerationException
     */
    public function ban(ModeratableUserInterface $admin, ModeratableUserInterface $target, ?\DateTimeImmutable $until, ?string $reason = null, array $details = []): void
    {
        $now = $this->clock->now();
        $this->assertMayActOn($admin, $target);
        $reason = $this->reason($reason, self::BANNED);
        if (null !== $until && $until <= $now) {
            throw new ModerationException('error.end_in_past');
        }

        $target->applyBan($until, $reason, $now);
        $this->save(self::BANNED, $admin, $target, $reason, ['until' => $until?->format(\DATE_ATOM), 'reason' => $reason] + $details);
    }

    /**
     * @param array<string, mixed> $details
     *
     * @throws ModerationException
     */
    public function unban(ModeratableUserInterface $admin, ModeratableUserInterface $target, ?string $reason = null, array $details = []): void
    {
        $this->assertMayActOn($admin, $target);
        if (!$target->isBanned($this->clock->now())) {
            throw new ModerationException('error.not_banned', ['%name%' => $target->getModerationName()]);
        }
        $reason = $this->reason($reason, self::UNBANNED);

        $target->liftBan();
        $this->save(self::UNBANNED, $admin, $target, $reason, array_filter(['reason' => $reason]) + $details);
    }

    /**
     * @param array<string, mixed> $details
     *
     * @throws ModerationException
     */
    public function mute(ModeratableUserInterface $admin, ModeratableUserInterface $target, \DateTimeImmutable $until, ?string $reason = null, array $details = []): void
    {
        $now = $this->clock->now();
        $this->assertMayActOn($admin, $target);
        $reason = $this->reason($reason, self::MUTED);
        if ($until <= $now) {
            throw new ModerationException('error.end_in_past');
        }

        $target->applyMute($until, $reason, $now);
        $this->save(self::MUTED, $admin, $target, $reason, ['until' => $until->format(\DATE_ATOM), 'reason' => $reason] + $details);
    }

    /**
     * @param array<string, mixed> $details
     *
     * @throws ModerationException
     */
    public function unmute(ModeratableUserInterface $admin, ModeratableUserInterface $target, ?string $reason = null, array $details = []): void
    {
        $this->assertMayActOn($admin, $target);
        if (!$target->isMuted($this->clock->now())) {
            throw new ModerationException('error.not_muted', ['%name%' => $target->getModerationName()]);
        }
        $reason = $this->reason($reason, self::UNMUTED);

        $target->liftMute();
        $this->save(self::UNMUTED, $admin, $target, $reason, array_filter(['reason' => $reason]) + $details);
    }

    /**
     * @param array<string, mixed> $details
     *
     * @throws ModerationException
     */
    public function grantAdmin(ModeratableUserInterface $admin, ModeratableUserInterface $target, ?string $reason = null, array $details = []): void
    {
        if ($target->isAdmin()) {
            throw new ModerationException('error.already_admin', ['%name%' => $target->getModerationName()]);
        }
        if ($target->isBanned($this->clock->now())) {
            throw new ModerationException('error.banned_cannot_be_admin');
        }
        $reason = $this->reason($reason, self::ADMIN_GRANTED);

        $target->grantAdmin();
        $this->save(self::ADMIN_GRANTED, $admin, $target, $reason, array_filter(['reason' => $reason]) + $details);
    }

    /**
     * @param array<string, mixed> $details
     *
     * @throws ModerationException
     */
    public function revokeAdmin(ModeratableUserInterface $admin, ModeratableUserInterface $target, ?string $reason = null, array $details = []): void
    {
        if (self::same($admin, $target)) {
            throw new ModerationException('error.cannot_revoke_self');
        }
        if (!$target->isAdmin()) {
            throw new ModerationException('error.not_admin', ['%name%' => $target->getModerationName()]);
        }
        $reason = $this->reason($reason, self::ADMIN_REVOKED);

        $target->revokeAdmin();
        $this->save(self::ADMIN_REVOKED, $admin, $target, $reason, array_filter(['reason' => $reason]) + $details);
    }

    /**
     * For the app's forum/message/chat guards: refuses a muted user.
     *
     * @throws ModerationException
     */
    public function assertNotMuted(ModeratableUserInterface $user, ?\DateTimeImmutable $now = null): void
    {
        if ($user->isMuted($now ?? $this->clock->now())) {
            throw new ModerationException('error.muted', [
                '%until%' => $user->getMutedUntil()?->format('Y-m-d H:i'),
                '%reason%' => (string) $user->getMuteReason(),
            ]);
        }
    }

    /**
     * Called by the bundle when an admin starts or stops impersonating a user;
     * ImpersonationVoter has already checked that they may.
     *
     * @internal
     */
    public function recordImpersonation(ModeratableUserInterface $admin, ModeratableUserInterface $target, bool $started): void
    {
        // Users from the session aren't the entity manager's.
        $admin = $this->managed($admin);
        $target = $this->managed($target);
        if (null === $admin || null === $target) {
            if ($started) {
                throw new \RuntimeException('Cannot impersonate: the admin or the user no longer exists.');
            }

            return;
        }

        $this->save($started ? self::IMPERSONATION_STARTED : self::IMPERSONATION_STOPPED, $admin, $target, null, []);
    }

    private function managed(ModeratableUserInterface $user): ?ModeratableUserInterface
    {
        return $this->entityManager->find($this->entityManager->getClassMetadata($user::class)->getName(), $user->getId());
    }

    private function assertMayActOn(ModeratableUserInterface $admin, ModeratableUserInterface $target): void
    {
        if (self::same($admin, $target)) {
            throw new ModerationException('error.cannot_target_self');
        }
        if ($this->protectAdmins && $target->isAdmin()) {
            throw new ModerationException('error.cannot_target_admin');
        }
    }

    private function reason(?string $reason, string $action): ?string
    {
        $reason = null === $reason ? null : trim($reason);
        if ('' === $reason) {
            $reason = null;
        }
        if (null === $reason && \in_array($action, $this->reasonRequired, true)) {
            throw new ModerationException('error.reason_required');
        }
        if (null !== $reason && mb_strlen($reason) > 500) {
            throw new ModerationException('error.reason_too_long');
        }

        return $reason;
    }

    /**
     * @param array<string, mixed> $details
     */
    private function save(string $action, ModeratableUserInterface $admin, ModeratableUserInterface $target, ?string $reason, array $details): void
    {
        $entry = $this->auditLog?->record($this->actionNames[$action] ?? $action, $admin, $target, $details, flush: false);
        $this->eventDispatcher?->dispatch(new UserModeratedEvent($action, $admin, $target, $reason, $entry));
        $this->entityManager->flush();
    }

    private static function same(ModeratableUserInterface $a, ModeratableUserInterface $b): bool
    {
        return $a === $b || (null !== $a->getId() && $a->getId() === $b->getId());
    }
}
