<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle;

use Stijnhau\ModerationBundle\Model\AbstractAuditLogEntry;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Stijnhau\ModerationBundle\Query\AuditLogReader;
use Stijnhau\ModerationBundle\Security\ActiveBanListener;
use Stijnhau\ModerationBundle\Security\BannedUserChecker;
use Stijnhau\ModerationBundle\Service\AuditLog;
use Stijnhau\ModerationBundle\Service\Moderation;
use Stijnhau\ModerationBundle\Service\Reports;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * stijnhau_moderation:
 *     user_class: App\Entity\User             # implements ModeratableUserInterface, uses ModerationTrait
 *     require_reason: true                     # or a list: [banned, muted]
 *     protect_admins: true                     # admins can't ban/mute other admins
 *     audit_log:
 *         entry_class: App\Entity\AuditLogEntry  # extends AbstractAuditLogEntry; ~ for no audit log
 *         per_page: 50
 *     actions:                                 # what the audit log calls each Moderation action
 *         banned: banned
 *         unbanned: unbanned
 *         muted: muted
 *         unmuted: unmuted
 *         admin_granted: admin_granted
 *         admin_revoked: admin_revoked
 *     reports:                                 # rules for Service\Reports
 *         details_min: 0                       # characters; 0: details are optional
 *         details_max: 1000
 *         one_open_per_user: false             # true: no second report while the first is open
 *         limiter: ~                           # a framework.rate_limiter name: reports per reporter
 *     enforcement:
 *         enabled: true                        # end banned users' open sessions (needs SecurityBundle)
 *         redirect_route: app_login
 *         priority: -10                        # kernel.request, after the firewall
 *         message_permanent: stijnhau_moderation.banned_permanent   # `security` domain
 *         message_temporary: stijnhau_moderation.banned_until
 */
final class StijnhauModerationBundle extends AbstractBundle
{
    private const array ACTIONS = [Moderation::BANNED, Moderation::UNBANNED, Moderation::MUTED, Moderation::UNMUTED, Moderation::ADMIN_GRANTED, Moderation::ADMIN_REVOKED];

    protected string $extensionAlias = 'stijnhau_moderation';

    public function configure(DefinitionConfigurator $definition): void
    {
        $actions = $definition->rootNode()
            ->children()
                ->scalarNode('user_class')->isRequired()->cannotBeEmpty()->end()
                ->variableNode('require_reason')
                    ->info('true/false for every action, or a list of the actions that need one (banned, muted, ...)')
                    ->defaultTrue()
                    ->validate()
                        ->ifTrue(static fn ($v) => !\is_bool($v) && !(\is_array($v) && array_is_list($v) && [] === array_diff($v, self::ACTIONS)))
                        ->thenInvalid('require_reason must be true, false or a list of: '.implode(', ', self::ACTIONS).'.')
                    ->end()
                ->end()
                ->booleanNode('protect_admins')->defaultTrue()->end()
                ->arrayNode('audit_log')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('entry_class')->defaultNull()->end()
                        ->integerNode('per_page')->defaultValue(50)->min(1)->end()
                    ->end()
                ->end()
                ->arrayNode('reports')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('details_min')->defaultValue(0)->min(0)->end()
                        ->integerNode('details_max')->defaultValue(1000)->min(1)->end()
                        ->booleanNode('one_open_per_user')->defaultFalse()->end()
                        ->scalarNode('limiter')->defaultNull()->end()
                    ->end()
                ->end()
                ->arrayNode('enforcement')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                        ->scalarNode('redirect_route')->defaultValue('app_login')->end()
                        ->integerNode('priority')->defaultValue(-10)->end()
                        ->scalarNode('message_permanent')->defaultValue('stijnhau_moderation.banned_permanent')->end()
                        ->scalarNode('message_temporary')->defaultValue('stijnhau_moderation.banned_until')->end()
                    ->end()
                ->end()
                ->arrayNode('actions')
                    ->addDefaultsIfNotSet()
                    ->children();
        foreach (self::ACTIONS as $action) {
            $actions->scalarNode($action)->defaultValue($action)->cannotBeEmpty()->end();
        }
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $resolve = [];
        foreach ($builder->getExtensionConfig($this->extensionAlias) as $config) {
            if (isset($config['user_class'])) {
                $resolve[ModeratableUserInterface::class] = $config['user_class'];
            }
        }

        $builder->prependExtensionConfig('doctrine', ['orm' => [
            'resolve_target_entities' => $resolve,
            'mappings' => [
                'StijnhauModerationBundle' => [
                    'type' => 'attribute',
                    'is_bundle' => false,
                    'dir' => __DIR__.'/Model',
                    'prefix' => 'Stijnhau\ModerationBundle\Model',
                ],
            ],
        ]]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $entryClass = $config['audit_log']['entry_class'];
        if (null !== $entryClass && class_exists($entryClass) && !is_subclass_of($entryClass, AbstractAuditLogEntry::class)) {
            throw new \InvalidArgumentException(\sprintf('stijnhau_moderation.audit_log.entry_class (%s) must extend %s.', $entryClass, AbstractAuditLogEntry::class));
        }

        $services = $container->services()->defaults()->private();

        if (null !== $entryClass) {
            $services->set(AuditLog::class)
                ->args([service('doctrine.orm.entity_manager'), service('clock'), $entryClass]);
            $services->set(AuditLogReader::class)
                ->args([service('doctrine.orm.entity_manager'), $entryClass, $config['audit_log']['per_page']]);
        }

        $services->set(Moderation::class)
            ->args([
                service('doctrine.orm.entity_manager'),
                service('clock'),
                null !== $entryClass ? service(AuditLog::class) : null,
                $config['actions'],
                \is_bool($config['require_reason']) ? ($config['require_reason'] ? self::ACTIONS : []) : $config['require_reason'],
                $config['protect_admins'],
                service('event_dispatcher')->nullOnInvalid(),
            ]);

        $services->set(Reports::class)
            ->args([
                service('doctrine.orm.entity_manager'),
                service('clock'),
                $config['reports']['details_min'],
                $config['reports']['details_max'],
                $config['reports']['one_open_per_user'],
                null !== $config['reports']['limiter'] ? service('limiter.'.$config['reports']['limiter']) : null,
            ]);

        if (!class_exists(SecurityBundle::class)) {
            return;
        }

        $services->set(BannedUserChecker::class)
            ->args([service('clock'), $config['enforcement']['message_permanent'], $config['enforcement']['message_temporary']]);

        if ($config['enforcement']['enabled']) {
            $services->set(ActiveBanListener::class)
                ->args([
                    service('security.helper'),
                    service('router'),
                    service('translator'),
                    service(BannedUserChecker::class),
                    service('clock'),
                    $config['enforcement']['redirect_route'],
                    service('event_dispatcher')->nullOnInvalid(),
                ])
                ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'priority' => $config['enforcement']['priority']]);
        }
    }
}
