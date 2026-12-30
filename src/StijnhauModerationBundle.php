<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle;

use Stijnhau\ModerationBundle\Model\AbstractAbuseFlag;
use Stijnhau\ModerationBundle\Model\AbstractAuditLogEntry;
use Stijnhau\ModerationBundle\Model\ModeratableUserInterface;
use Stijnhau\ModerationBundle\Query\AuditLogReader;
use Stijnhau\ModerationBundle\Security\ActiveBanListener;
use Stijnhau\ModerationBundle\Security\BannedUserChecker;
use Stijnhau\ModerationBundle\Security\ImpersonationListener;
use Stijnhau\ModerationBundle\Security\ImpersonationRuleInterface;
use Stijnhau\ModerationBundle\Security\ImpersonationVoter;
use Stijnhau\ModerationBundle\Service\AbuseFlags;
use Stijnhau\ModerationBundle\Service\AuditLog;
use Stijnhau\ModerationBundle\Service\Impersonation;
use Stijnhau\ModerationBundle\Service\Moderation;
use Stijnhau\ModerationBundle\Service\Reports;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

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
 *         impersonation_started: impersonation_started
 *         impersonation_stopped: impersonation_stopped
 *     reports:                                 # rules for Service\Reports
 *         details_min: 0                       # characters; 0: details are optional
 *         details_max: 1000
 *         one_open_per_user: false             # true: no second report while the first is open
 *         limiter: ~                           # a framework.rate_limiter name: reports per reporter
 *     abuse_flags:
 *         flag_class: ~                        # extends AbstractAbuseFlag; ~ for no abuse flags
 *         repeated_reports:                    # flag a user when this many open reports, from this
 *             enabled: true                    # many people, came in within this many days
 *             min_reports: 3
 *             min_reporters: 2
 *             days: 7
 *         linked_accounts:
 *             min_accounts: 3                  # fewer that share an address is common
 *     enforcement:
 *         enabled: true                        # end banned users' open sessions (needs SecurityBundle)
 *         redirect_route: app_login
 *         priority: -10                        # kernel.request, after the firewall
 *         message_permanent: stijnhau_moderation.banned_permanent   # `security` domain
 *         message_temporary: stijnhau_moderation.banned_until
 *     impersonation:
 *         enabled: false                       # needs the audit log, SecurityBundle 8.2 and switch_user in security.yaml
 *         admin_role: ROLE_ADMIN
 */
final class StijnhauModerationBundle extends AbstractBundle
{
    private const array ACTIONS = [Moderation::BANNED, Moderation::UNBANNED, Moderation::MUTED, Moderation::UNMUTED, Moderation::ADMIN_GRANTED, Moderation::ADMIN_REVOKED];

    /** Logged, but nothing an admin gives a reason for. */
    private const array IMPERSONATION_ACTIONS = [Moderation::IMPERSONATION_STARTED, Moderation::IMPERSONATION_STOPPED];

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
                ->arrayNode('abuse_flags')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('flag_class')->defaultNull()->end()
                        ->arrayNode('repeated_reports')
                            ->canBeDisabled()
                            ->children()
                                ->integerNode('min_reports')->defaultValue(3)->min(1)->end()
                                ->integerNode('min_reporters')->defaultValue(2)->min(1)->end()
                                ->integerNode('days')->defaultValue(7)->min(1)->end()
                            ->end()
                        ->end()
                        ->arrayNode('linked_accounts')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('min_accounts')->defaultValue(3)->min(2)->end()
                            ->end()
                        ->end()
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
                ->arrayNode('impersonation')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('admin_role')->defaultValue('ROLE_ADMIN')->cannotBeEmpty()->end()
                    ->end()
                ->end()
                ->arrayNode('actions')
                    ->addDefaultsIfNotSet()
                    ->children();
        foreach ([...self::ACTIONS, ...self::IMPERSONATION_ACTIONS] as $action) {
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

        if ($config['impersonation']['enabled'] && null === $entryClass) {
            throw new \InvalidArgumentException('stijnhau_moderation.impersonation needs stijnhau_moderation.audit_log.entry_class: impersonating is always logged.');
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

        $flags = $config['abuse_flags'];
        $flagClass = $flags['flag_class'];
        if (null !== $flagClass) {
            if (class_exists($flagClass) && !is_subclass_of($flagClass, AbstractAbuseFlag::class)) {
                throw new \InvalidArgumentException(\sprintf('stijnhau_moderation.abuse_flags.flag_class (%s) must extend %s.', $flagClass, AbstractAbuseFlag::class));
            }
            $services->set(AbuseFlags::class)
                ->args([
                    service('doctrine.orm.entity_manager'),
                    service('clock'),
                    $flagClass,
                    $flags['repeated_reports']['enabled'],
                    $flags['repeated_reports']['min_reports'],
                    $flags['repeated_reports']['min_reporters'],
                    $flags['repeated_reports']['days'],
                    $flags['linked_accounts']['min_accounts'],
                ]);
        }

        $services->set(Reports::class)
            ->args([
                service('doctrine.orm.entity_manager'),
                service('clock'),
                $config['reports']['details_min'],
                $config['reports']['details_max'],
                $config['reports']['one_open_per_user'],
                null !== $config['reports']['limiter'] ? service('limiter.'.$config['reports']['limiter']) : null,
                null !== $flagClass ? service(AbuseFlags::class) : null,
            ]);

        if (!class_exists(SecurityBundle::class)) {
            return;
        }

        $services->set(BannedUserChecker::class)
            ->args([service('clock'), $config['enforcement']['message_permanent'], $config['enforcement']['message_temporary']]);

        if ($config['impersonation']['enabled']) {
            $builder->registerForAutoconfiguration(ImpersonationRuleInterface::class)->addTag('stijnhau_moderation.impersonation_rule');
            $services->set(Impersonation::class)
                ->args([service('security.token_storage'), service('security.authorization_checker'), service('security.impersonate_url_generator')]);
            $services->set(ImpersonationVoter::class)
                ->args([
                    service('security.access.decision_manager'),
                    service('clock'),
                    $config['impersonation']['admin_role'],
                    tagged_iterator('stijnhau_moderation.impersonation_rule'),
                ])
                ->tag('security.voter');
            $services->set(ImpersonationListener::class)
                ->args([service(Moderation::class), service('security.token_storage')])
                ->tag('kernel.event_listener', ['event' => SwitchUserEvent::class, 'method' => 'onSwitch'])
                ->tag('kernel.event_listener', ['event' => LogoutEvent::class, 'method' => 'onLogout']);
        }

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
