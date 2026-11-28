<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Exception;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A moderation action refused by one of its rules, or a muted user trying
 * to write. The message is a key in the `stijnhau_moderation` translation
 * domain: `$e->trans($translator)`, or hand it to a `|trans` filter.
 */
final class ModerationException extends \DomainException implements TranslatableInterface
{
    public const string DOMAIN = 'stijnhau_moderation';

    /**
     * @param array<string, string|int|null> $parameters
     */
    public function __construct(string $key, private readonly array $parameters = [])
    {
        parent::__construct($key);
    }

    public function getKey(): string
    {
        return $this->getMessage();
    }

    /**
     * @return array<string, string|int|null>
     */
    public function getParameters(): array
    {
        return $this->parameters;
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans($this->getMessage(), $this->parameters, self::DOMAIN, $locale);
    }
}
