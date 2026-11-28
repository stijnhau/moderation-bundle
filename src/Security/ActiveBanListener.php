<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Security;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Stijnhau\ModerationBundle\Event\BannedUserLoggedOutEvent;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The login checker only runs when someone signs in; this ends the session
 * of a user who is banned while signed in, on their very next request:
 * logged out, a flash with the ban message, sent to the login route.
 * Registered on kernel.request after the firewall has loaded the user.
 */
final class ActiveBanListener
{
    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly TranslatorInterface $translator,
        private readonly BannedUserChecker $checker,
        private readonly ClockInterface $clock,
        private readonly string $redirectRoute,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof ModeratableUserInterface || !$user->isBanned($this->clock->now())) {
            return;
        }

        // Runs the normal logout chain (which invalidates the session).
        $this->security->logout(false);

        $request = $event->getRequest();
        if ($request->hasSession() && ($session = $request->getSession()) instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $this->translator->trans($this->checker->messageKey($user), $this->checker->messageData($user), 'security'));
        }

        $loggedOut = new BannedUserLoggedOutEvent($user, $request, new RedirectResponse($this->urlGenerator->generate($this->redirectRoute)));
        $this->eventDispatcher?->dispatch($loggedOut);
        $event->setResponse($loggedOut->response);
        // A ban wins over whatever later request listeners would do with this user.
        $event->stopPropagation();
    }
}
