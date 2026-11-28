<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Model;

/**
 * What moderation needs from the app's user entity. Use ModerationTrait for
 * the ban/mute state (it implements everything below except the identity
 * and admin-role methods). The audit log's associations point at this
 * interface; the bundle resolves it to `stijnhau_moderation.user_class`.
 */
interface ModeratableUserInterface
{
    public function getId(): ?int;

    /** How the user is named in the audit log and in messages. */
    public function getModerationName(): string;

    public function isAdmin(): bool;

    public function grantAdmin(): void;

    public function revokeAdmin(): void;

    public function isBanned(?\DateTimeImmutable $now = null): bool;

    public function getBannedAt(): ?\DateTimeImmutable;

    /** Null while banned: a permanent ban. */
    public function getBannedUntil(): ?\DateTimeImmutable;

    public function getBanReason(): ?string;

    public function applyBan(?\DateTimeImmutable $until, ?string $reason, \DateTimeImmutable $at): void;

    public function liftBan(): void;

    public function isMuted(?\DateTimeImmutable $now = null): bool;

    public function getMutedUntil(): ?\DateTimeImmutable;

    public function getMuteReason(): ?string;

    public function applyMute(\DateTimeImmutable $until, ?string $reason, \DateTimeImmutable $at): void;

    public function liftMute(): void;
}
