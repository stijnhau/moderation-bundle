<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Model;

use Doctrine\ORM\Mapping as ORM;

/**
 * One thing an admin (or the system: no actor) did - never changed after.
 * The app maps a concrete subclass (any class/table name, extra columns).
 *
 * `action` is a string so each app keeps its own action names (usually a
 * backed enum's value). `subject` is a frozen description of what was acted
 * on - a user's name at the time, or a non-user target ("World 2 (#5)") -
 * so the log stays true after renames and deletions; `subjectUser` links
 * the user while it exists.
 */
#[ORM\MappedSuperclass]
abstract class AbstractAuditLogEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    protected ?int $id = null;

    #[ORM\Column(length: 50)]
    protected string $action;

    #[ORM\ManyToOne(targetEntity: ModeratableUserInterface::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    protected ?ModeratableUserInterface $actor;

    #[ORM\ManyToOne(targetEntity: ModeratableUserInterface::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    protected ?ModeratableUserInterface $subjectUser;

    #[ORM\Column(length: 255, nullable: true)]
    protected ?string $subject;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    protected array $details;

    #[ORM\Column]
    protected \DateTimeImmutable $createdAt;

    /**
     * @param array<string, mixed> $details
     */
    public function __construct(string $action, ?ModeratableUserInterface $actor, ?ModeratableUserInterface $subjectUser, ?string $subject, array $details, \DateTimeImmutable $createdAt)
    {
        $this->action = $action;
        $this->actor = $actor;
        $this->subjectUser = $subjectUser;
        $this->subject = $subject;
        $this->details = $details;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    /** Null: done by the system (a console command, a scheduled job). */
    public function getActor(): ?ModeratableUserInterface
    {
        return $this->actor;
    }

    public function getSubjectUser(): ?ModeratableUserInterface
    {
        return $this->subjectUser;
    }

    public function getSubject(): ?string
    {
        return $this->subject;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDetails(): array
    {
        return $this->details;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
