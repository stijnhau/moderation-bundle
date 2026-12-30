<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Service;

use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Impersonate\ImpersonateUrlGenerator;

/**
 * An admin using the site as one of its users, through Symfony's switch_user.
 * This hands out the forms that start and stop it, for pages drawn by
 * JavaScript; Twig has impersonation_button() and impersonation_exit_button().
 */
final class Impersonation
{
    /** The route that starts and stops it: security.yaml's switch_user path. */
    public const string ROUTE = 'stijnhau_moderation_impersonate';

    /** Whether the current user may impersonate the given one: security.yaml's switch_user role. */
    public const string ATTRIBUTE = 'MODERATION_IMPERSONATE';

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly ImpersonateUrlGenerator $urlGenerator,
    ) {
    }

    public function isActive(): bool
    {
        return $this->tokenStorage->getToken() instanceof SwitchUserToken;
    }

    /**
     * Submit it as a real form (POST), not with fetch(): the whole page changes.
     *
     * @return array{action: string, fields: array<string, string>}|null null: not allowed
     */
    public function startForm(ModeratableUserInterface&UserInterface $target, string $landOn): ?array
    {
        if (!$this->authorizationChecker->isGranted(self::ATTRIBUTE, $target)) {
            return null;
        }

        return self::form($this->urlGenerator->generateImpersonationForm($target->getUserIdentifier(), $landOn));
    }

    /** @return array{action: string, fields: array<string, string>}|null null: nobody is being impersonated */
    public function exitForm(string $landOn): ?array
    {
        return $this->isActive() ? self::form($this->urlGenerator->generateExitForm($landOn)) : null;
    }

    /**
     * @param array{action: string, fields: array<string, string>, ...} $form
     *
     * @return array{action: string, fields: array<string, string>}
     */
    private static function form(array $form): array
    {
        return ['action' => $form['action'], 'fields' => $form['fields']];
    }
}
