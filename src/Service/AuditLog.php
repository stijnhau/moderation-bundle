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

    /**
     * An entry's details as one line for a list: a free-text `note` as-is,
     * anything else as "key: value" pairs.
     *
     * @param array<string, mixed> $details
     */
    public static function summarize(array $details): ?string
    {
        if ([] === $details) {
            return null;
        }
        if (isset($details['note']) && 1 === \count($details)) {
            return (string) $details['note'];
        }

        return implode(', ', array_map(
            static fn (string|int $key, mixed $value) => $key.': '.match (true) {
                null === $value => '-',
                \is_bool($value) => $value ? 'yes' : 'no',
                \is_scalar($value) => (string) $value,
                default => (string) json_encode($value),
            },
            array_keys($details),
            $details,
        ));
    }

    /** "Name (#id)" - the frozen description a user subject gets. */
    public static function describe(ModeratableUserInterface $user): string
    {
        return null !== $user->getId() ? \sprintf('%s (#%d)', $user->getModerationName(), $user->getId()) : $user->getModerationName();
    }
}
