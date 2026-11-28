<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Model;

use Doctrine\ORM\Mapping as ORM;

/**
 * Ban and mute state for a ModeratableUserInterface entity: add `use
 * ModerationTrait;` to the user class (the columns are mapped on it).
 *
 * A ban keeps the user out (login and any open session) until bannedUntil,
 * or for good when that's null. A mute only stops them writing to others
 * (the app's forum/message guards ask isMuted()) and always ends.
 */
trait ModerationTrait
{
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $bannedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $bannedUntil = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $banReason = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $mutedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $mutedUntil = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $muteReason = null;

    public function isBanned(?\DateTimeImmutable $now = null): bool
    {
        return null !== $this->bannedAt && (null === $this->bannedUntil || $this->bannedUntil > ($now ?? new \DateTimeImmutable()));
    }

    public function getBannedAt(): ?\DateTimeImmutable
    {
        return $this->bannedAt;
    }

    public function getBannedUntil(): ?\DateTimeImmutable
    {
        return $this->bannedUntil;
    }

    public function getBanReason(): ?string
    {
        return $this->banReason;
    }

    public function applyBan(?\DateTimeImmutable $until, ?string $reason, \DateTimeImmutable $at): void
    {
        $this->bannedAt = $at;
        $this->bannedUntil = $until;
        $this->banReason = $reason;
    }

    public function liftBan(): void
    {
        $this->bannedAt = null;
        $this->bannedUntil = null;
        $this->banReason = null;
    }

    public function isMuted(?\DateTimeImmutable $now = null): bool
    {
        return null !== $this->mutedUntil && $this->mutedUntil > ($now ?? new \DateTimeImmutable());
    }

    public function getMutedAt(): ?\DateTimeImmutable
    {
        return $this->mutedAt;
    }

    public function getMutedUntil(): ?\DateTimeImmutable
    {
        return $this->mutedUntil;
    }

    public function getMuteReason(): ?string
    {
        return $this->muteReason;
    }

    public function applyMute(\DateTimeImmutable $until, ?string $reason, \DateTimeImmutable $at): void
    {
        $this->mutedAt = $at;
        $this->mutedUntil = $until;
        $this->muteReason = $reason;
    }

    public function liftMute(): void
    {
        $this->mutedAt = null;
        $this->mutedUntil = null;
        $this->muteReason = null;
    }
}
