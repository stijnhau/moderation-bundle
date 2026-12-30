<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Tests\App;

use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Stijnhau\ModerationBundle\Security\ImpersonationRuleInterface;

final class NobodyImpersonatesGhosts implements ImpersonationRuleInterface
{
    public function mayImpersonate(ModeratableUserInterface $admin, ModeratableUserInterface $target): bool
    {
        return 'ghost' !== $target->getModerationName();
    }
}
