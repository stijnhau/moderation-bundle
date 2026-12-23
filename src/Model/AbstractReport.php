<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Model;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A user asking the admins to look at another user, or at something they
 * wrote. The app maps a concrete subclass (any class/table name, extra
 * columns and relations) and hands it to Service\Reports.
 *
 * `reason` and `resolution` are strings so each app keeps its own lists; a
 * subclass can narrow getReason() to its enum. A report is open until it has
 * a `resolvedAt`; `resolution` is what came of it.
 */
#[ORM\MappedSuperclass]
abstract class AbstractReport
{
    public const string RESOLVED = 'resolved';
    public const string DISMISSED = 'dismissed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ModeratableUserInterface::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    protected ModeratableUserInterface $reporter;

    #[ORM\ManyToOne(targetEntity: ModeratableUserInterface::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    protected ModeratableUserInterface $reportedUser;

    #[ORM\Column(length: 32)]
    protected string $reason;

    /** What the reporter added, as plain text. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    protected ?string $details;

    /**
     * What the reported content said at the time: it may be edited or
     * deleted later, also because of this report. Null for a report about
     * the user as such.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    protected ?string $contentSnapshot;

    /** Where the content was, for an admin to see it in context. */
    #[ORM\Column(length: 255, nullable: true)]
    protected ?string $contentUrl;

    #[ORM\Column]
    protected \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    protected ?\DateTimeImmutable $resolvedAt = null;

    /** Also null on a closed report when that admin's account is gone. */
    #[ORM\ManyToOne(targetEntity: ModeratableUserInterface::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    protected ?ModeratableUserInterface $resolvedBy = null;

    #[ORM\Column(length: 32, nullable: true)]
    protected ?string $resolution = null;

    /** For the admins; not meant for the reporter or the reported user. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    protected ?string $resolutionNote = null;

    public function __construct(ModeratableUserInterface $reporter, ModeratableUserInterface $reportedUser, \BackedEnum|string $reason, ?string $details, \DateTimeImmutable $createdAt, ?string $contentSnapshot = null, ?string $contentUrl = null)
    {
        $this->reporter = $reporter;
        $this->reportedUser = $reportedUser;
        $this->reason = self::string($reason);
        $this->details = self::text($details);
        $this->createdAt = $createdAt;
        $this->contentSnapshot = $contentSnapshot;
        $this->contentUrl = $contentUrl;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getReporter(): ModeratableUserInterface
    {
        return $this->reporter;
    }

    public function getReportedUser(): ModeratableUserInterface
    {
        return $this->reportedUser;
    }

    public function getReason(): \BackedEnum|string
    {
        return $this->reason;
    }

    public function getDetails(): ?string
    {
        return $this->details;
    }

    public function getContentSnapshot(): ?string
    {
        return $this->contentSnapshot;
    }

    public function getContentUrl(): ?string
    {
        return $this->contentUrl;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isOpen(): bool
    {
        return null === $this->resolvedAt;
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    public function getResolvedBy(): ?ModeratableUserInterface
    {
        return $this->resolvedBy;
    }

    /** Null while open. */
    public function getResolution(): \BackedEnum|string|null
    {
        return $this->resolution;
    }

    public function getResolutionNote(): ?string
    {
        return $this->resolutionNote;
    }

    /** Service\Reports::close() calls this, after checking the rules. */
    public function close(\BackedEnum|string $resolution, ModeratableUserInterface $admin, ?string $note, \DateTimeImmutable $at): void
    {
        if (!$this->isOpen()) {
            throw new \LogicException('This report is already closed.');
        }

        $this->resolution = self::string($resolution);
        $this->resolvedBy = $admin;
        $this->resolutionNote = self::text($note);
        $this->resolvedAt = $at;
    }

    private static function string(\BackedEnum|string $value): string
    {
        return $value instanceof \BackedEnum ? (string) $value->value : $value;
    }

    private static function text(?string $text): ?string
    {
        $text = trim((string) $text);

        return '' === $text ? null : $text;
    }
}
