<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Model;

use Doctrine\ORM\Mapping as ORM;
use Stijnhau\ModerationBundle\Exception\ModerationException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Take a look at this user", raised by the system when it sees a pattern -
 * see Service\AbuseFlags. Only a signal: raising or dismissing one does
 * nothing to the user. The app maps a concrete subclass, keeping this
 * constructor.
 *
 * `details` are the facts behind it, not a text, so every admin reads it in
 * their own language: `$flag->trans($translator)`, or `{{ flag|trans }}`.
 * Only a `note` is shown as it is. For a reason of its own the app overrides
 * trans(), or adds `abuse_flag.<reason>` to the stijnhau_moderation domain;
 * its parameters are the details.
 */
#[ORM\MappedSuperclass]
abstract class AbstractAbuseFlag implements TranslatableInterface
{
    /** Several open reports, from several people, in a short time. */
    public const string REPEATED_REPORTS = 'repeated_reports';
    /** Several accounts that look like one person's. */
    public const string MULTI_ACCOUNTING = 'multi_accounting';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    protected ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ModeratableUserInterface::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    protected ModeratableUserInterface $flaggedUser;

    #[ORM\Column(length: 32)]
    protected string $reason;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    protected array $details;

    #[ORM\Column]
    protected \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    protected ?\DateTimeImmutable $reviewedAt = null;

    /** Also null on a dismissed flag when that admin's account is gone. */
    #[ORM\ManyToOne(targetEntity: ModeratableUserInterface::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    protected ?ModeratableUserInterface $reviewedBy = null;

    /**
     * @param array<string, mixed> $details anything JSON can hold
     */
    public function __construct(ModeratableUserInterface $flaggedUser, \BackedEnum|string $reason, array $details, \DateTimeImmutable $createdAt)
    {
        $this->flaggedUser = $flaggedUser;
        $this->reason = $reason instanceof \BackedEnum ? (string) $reason->value : $reason;
        $this->details = $details;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFlaggedUser(): ModeratableUserInterface
    {
        return $this->flaggedUser;
    }

    public function getReason(): \BackedEnum|string
    {
        return $this->reason;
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

    public function isOpen(): bool
    {
        return null === $this->reviewedAt;
    }

    public function getReviewedAt(): ?\DateTimeImmutable
    {
        return $this->reviewedAt;
    }

    public function getReviewedBy(): ?ModeratableUserInterface
    {
        return $this->reviewedBy;
    }

    /** Service\AbuseFlags::dismiss() calls this, after checking the rules. */
    public function dismiss(ModeratableUserInterface $admin, \DateTimeImmutable $at): void
    {
        if (!$this->isOpen()) {
            throw new \LogicException('This flag is already dismissed.');
        }

        $this->reviewedBy = $admin;
        $this->reviewedAt = $at;
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        if (isset($this->details['note'])) {
            return (string) $this->details['note'];
        }

        $parameters = [];
        foreach ($this->details as $name => $value) {
            $parameters['%'.$name.'%'] = \is_array($value) ? implode(', ', $value) : (string) $value;
        }

        return $translator->trans('abuse_flag.'.$this->reason, $parameters, ModerationException::DOMAIN, $locale);
    }
}
