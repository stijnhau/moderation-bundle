<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Security;

use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Stijnhau\ModerationBundle\Service\Moderation;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;
use Symfony\Component\Security\Http\Firewall\SwitchUserListener;

/**
 * Puts the start and the end of every impersonation in the audit log. The
 * start is saved before the switch happens: when that fails, so does the
 * switch. A session that just expires leaves no end.
 */
final class ImpersonationListener
{
    public function __construct(
        private readonly Moderation $moderation,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    public function onSwitch(SwitchUserEvent $event): void
    {
        $token = $event->getToken();
        if ($token instanceof SwitchUserToken) {
            $this->record($token, true);

            return;
        }

        $current = $this->tokenStorage->getToken();
        if (!$current instanceof SwitchUserToken) {
            return;
        }
        // Symfony ends the current one before it checks the next, and carries on with it if that is refused.
        if (SwitchUserListener::EXIT_VALUE !== $event->getRequest()->getPayload()->get('_switch_user')) {
            throw new AccessDeniedException('Stop impersonating this user first.');
        }
        $this->record($current, false);
    }

    /** Logging out while impersonating ends the admin's own session with it. */
    public function onLogout(LogoutEvent $event): void
    {
        if (($token = $event->getToken()) instanceof SwitchUserToken) {
            $this->record($token, false);
        }
    }

    private function record(SwitchUserToken $token, bool $started): void
    {
        $admin = $token->getOriginalToken()->getUser();
        $target = $token->getUser();
        if (!$admin instanceof ModeratableUserInterface || !$target instanceof ModeratableUserInterface) {
            throw new \LogicException(\sprintf('Impersonation needs users that implement %s.', ModeratableUserInterface::class));
        }

        $this->moderation->recordImpersonation($admin, $target, $started);
    }
}
