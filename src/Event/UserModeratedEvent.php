<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Event;

use Stijnhau\ModerationBundle\Model\AbstractAuditLogEntry;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;

/**
 * An admin banned, unbanned, muted, unmuted, granted or revoked admin on a
 * user, or started or stopped impersonating them - dispatched before the change is flushed, so a listener's own
 * writes (an extra column, a notification) land in the same flush.
 * `$action` is one of the Moderation::* constants.
 */
final class UserModeratedEvent
{
    public function __construct(
        public readonly string $action,
        public readonly ModeratableUserInterface $admin,
        public readonly ModeratableUserInterface $target,
        public readonly ?string $reason,
        public readonly ?AbstractAuditLogEntry $entry,
    ) {
    }
}
