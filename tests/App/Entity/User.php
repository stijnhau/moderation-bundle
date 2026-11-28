<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Stijnhau\ModerationBundle\Model\ModerationTrait;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
class User implements UserInterface, ModeratableUserInterface
{
    use ModerationTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(unique: true)] public string $name,
        #[ORM\Column] private bool $admin = false,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getModerationName(): string
    {
        return $this->name;
    }

    public function isAdmin(): bool
    {
        return $this->admin;
    }

    public function grantAdmin(): void
    {
        $this->admin = true;
    }

    public function revokeAdmin(): void
    {
        $this->admin = false;
    }

    public function getRoles(): array
    {
        return $this->admin ? ['ROLE_ADMIN'] : ['ROLE_USER'];
    }

    public function getUserIdentifier(): string
    {
        return $this->name;
    }
}
