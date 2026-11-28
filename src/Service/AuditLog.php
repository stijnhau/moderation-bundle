<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Stijnhau\ModerationBundle\Model\AbstractAuditLogEntry;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;

/**
 * Records what an admin (or, with no actor, the system) did. Moderation
 * records its own actions; the app records everything else it wants in the
 * same log - world edits, cash adjustments, ... - with its own action names.
 */
final class AuditLog
{
    /**
     * @param class-string<AbstractAuditLogEntry> $entryClass
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly string $entryClass,
    ) {
    }

    /**
     * @param \BackedEnum|string                   $action  stored as its (string) value
     * @param ModeratableUserInterface|string|null $subject a user (linked, and named as it is now) or a description
     * @param array<string, mixed>                 $details anything JSON can hold
     * @param bool                                 $flush   false: only persisted, for the caller to flush with its own change
     */
    public function record(\BackedEnum|string $action, ?ModeratableUserInterface $actor, ModeratableUserInterface|string|null $subject = null, array $details = [], bool $flush = true): AbstractAuditLogEntry
    {
        $subjectUser = $subject instanceof ModeratableUserInterface ? $subject : null;
        $description = $subject instanceof ModeratableUserInterface ? self::describe($subject) : $subject;

        $entry = new ($this->entryClass)(
            $action instanceof \BackedEnum ? (string) $action->value : $action,
            $actor,
            $subjectUser,
            $description,
            $details,
            $this->clock->now(),
        );
        $this->entityManager->persist($entry);
        if ($flush) {
            $this->entityManager->flush();
        }

        return $entry;
    }

    /** "Name (#id)" - the frozen description a user subject gets. */
    public static function describe(ModeratableUserInterface $user): string
    {
        return null !== $user->getId() ? \sprintf('%s (#%d)', $user->getModerationName(), $user->getId()) : $user->getModerationName();
    }
}
