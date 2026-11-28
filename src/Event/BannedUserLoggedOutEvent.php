<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Event;

use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A banned user's open session was just ended (ActiveBanListener). The
 * response may be changed or replaced - e.g. to expire an extra cookie, or
 * answer an API request with JSON instead of the redirect.
 */
final class BannedUserLoggedOutEvent
{
    public function __construct(
        public readonly ModeratableUserInterface $user,
        public readonly Request $request,
        public Response $response,
    ) {
    }
}
