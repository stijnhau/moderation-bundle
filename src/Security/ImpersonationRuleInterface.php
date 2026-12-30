<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Security;

use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;

/**
 * An app's own say in who can be impersonated, such as nobody whose account
 * was deleted. Implement it in any (autoconfigured) service; every rule has to
 * agree, on top of ImpersonationVoter's.
 */
interface ImpersonationRuleInterface
{
    public function mayImpersonate(ModeratableUserInterface $admin, ModeratableUserInterface $target): bool;
}
