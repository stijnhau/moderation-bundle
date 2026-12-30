<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Security;

use Psr\Clock\ClockInterface;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Stijnhau\ModerationBundle\Service\Impersonation;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Who may impersonate whom: an admin, never themselves, and never another
 * admin, whose powers they would get without their own name in the audit log.
 * Not a banned user either: the ban would end the admin's session too.
 *
 * @extends Voter<string, ModeratableUserInterface>
 */
final class ImpersonationVoter extends Voter
{
    /**
     * @param iterable<ImpersonationRuleInterface> $rules
     */
    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
        private readonly ClockInterface $clock,
        private readonly string $adminRole,
        private readonly iterable $rules,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return Impersonation::ATTRIBUTE === $attribute && $subject instanceof ModeratableUserInterface;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $admin = $token->getUser();
        // The token's role, not isAdmin(): a sign-in that still waits for its second factor has none.
        if (!$admin instanceof ModeratableUserInterface
            || !$this->accessDecisionManager->decide($token, [$this->adminRole])
            || $admin->getId() === $subject->getId()
            || $subject->isAdmin()
            || $subject->isBanned($this->clock->now())
        ) {
            return false;
        }

        foreach ($this->rules as $rule) {
            if (!$rule->mayImpersonate($admin, $subject)) {
                return false;
            }
        }

        return true;
    }
}
