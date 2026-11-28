<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Security;

use Psr\Clock\ClockInterface;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Refuses a banned user at login, however they sign in. Use it as the
 * firewall's `user_checker`, or call it from the app's own checker. The
 * message (key + %reason%/%until%) is translated in the `security` domain,
 * like every login error.
 */
final class BannedUserChecker implements UserCheckerInterface
{
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly string $permanentMessage,
        private readonly string $temporaryMessage,
    ) {
    }

    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof ModeratableUserInterface && $user->isBanned($this->clock->now())) {
            throw new CustomUserMessageAccountStatusException($this->messageKey($user), $this->messageData($user));
        }
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
    }

    public function messageKey(ModeratableUserInterface $user): string
    {
        return null === $user->getBannedUntil() ? $this->permanentMessage : $this->temporaryMessage;
    }

    /**
     * @return array<string, string>
     */
    public function messageData(ModeratableUserInterface $user): array
    {
        return [
            '%reason%' => (string) $user->getBanReason(),
            '%until%' => (string) $user->getBannedUntil()?->format('Y-m-d H:i'),
        ];
    }
}
