<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Tests\App;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Stijnhau\ModerationBundle\Query\AuditLogReader;
use Stijnhau\ModerationBundle\Security\BannedUserChecker;
use Stijnhau\ModerationBundle\Service\AbuseFlags;
use Stijnhau\ModerationBundle\Service\AuditLog;
use Stijnhau\ModerationBundle\Service\Impersonation;
use Stijnhau\ModerationBundle\Service\Moderation;
use Stijnhau\ModerationBundle\Service\Reports;
use Stijnhau\ModerationBundle\StijnhauModerationBundle;
use Stijnhau\ModerationBundle\Tests\App\Entity\AbuseFlag;
use Stijnhau\ModerationBundle\Tests\App\Entity\AuditLogEntry;
use Stijnhau\ModerationBundle\Tests\App\Entity\User;
use Stijnhau\ModerationBundle\Tests\App\Repository\AbuseFlagRepository;
use Stijnhau\ModerationBundle\Tests\App\Repository\ReportRepository;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new SecurityBundle();
        yield new StijnhauModerationBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/stijnhau_moderation_bundle_tests/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/stijnhau_moderation_bundle_tests/log';
    }

    public function home(): Response
    {
        return new Response('home');
    }

    /** What a page drawn by JavaScript gets, and who is asking. */
    public function forms(string $name): Response
    {
        $container = $this->getContainer();
        $impersonation = $container->get('test.'.Impersonation::class);
        $target = $container->get('doctrine.orm.entity_manager')->getRepository(User::class)->findOneBy(['name' => $name]);

        return new JsonResponse([
            'as' => $container->get('test.security')->getUser()?->getUserIdentifier(),
            'start' => $impersonation->startForm($target, '/'),
            'exit' => $impersonation->exitForm('/login'),
        ]);
    }

    public function token(): Response
    {
        return new Response($this->getContainer()->get('test.csrf')->getToken('switch_user')->getValue());
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'csrf_protection' => true,
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'translator' => ['fallbacks' => ['en']],
            'default_locale' => 'en',
            'router' => ['utf8' => true],
            'cache' => ['app' => 'cache.adapter.array'],
            'rate_limiter' => ['reports' => ['policy' => 'fixed_window', 'limit' => 3, 'interval' => '1 hour']],
        ]);
        $container->extension('doctrine', [
            'dbal' => ['url' => 'sqlite:///:memory:'],
            'orm' => ['mappings' => ['TestApp' => [
                'type' => 'attribute',
                'is_bundle' => false,
                'dir' => __DIR__.'/Entity',
                'prefix' => 'Stijnhau\ModerationBundle\Tests\App\Entity',
            ]]],
        ]);
        $container->extension('security', [
            'providers' => ['users' => ['entity' => ['class' => User::class, 'property' => 'name']]],
            'firewalls' => ['main' => ['lazy' => true, 'provider' => 'users', 'user_checker' => BannedUserChecker::class, 'logout' => ['path' => '/logout'], 'switch_user' => ['role' => Impersonation::ATTRIBUTE, 'path' => Impersonation::ROUTE, 'enable_csrf' => true]]],
        ]);
        $container->extension('stijnhau_moderation', [
            'user_class' => User::class,
            'audit_log' => ['entry_class' => AuditLogEntry::class],
            'actions' => ['banned' => 'user.banned'],
            'reports' => ['details_min' => 5, 'details_max' => 40, 'one_open_per_user' => true, 'limiter' => 'reports'],
            'abuse_flags' => ['flag_class' => AbuseFlag::class],
            'enforcement' => ['redirect_route' => 'login'],
            'impersonation' => ['enabled' => true],
        ]);
        $services = $container->services();
        foreach ([Moderation::class, AuditLog::class, AuditLogReader::class, BannedUserChecker::class, Reports::class, AbuseFlags::class, Impersonation::class] as $id) {
            $services->alias('test.'.$id, $id)->public();
        }
        $services->alias('test.csrf', 'security.csrf.token_manager')->public();
        $services->alias('test.security', 'security.helper')->public();
        $services->set(AbuseFlagRepository::class)->autowire()->autoconfigure()->public();
        $services->set(ReportRepository::class)->autowire()->autoconfigure()->public();
        $services->set(NobodyImpersonatesGhosts::class)->autoconfigure();
        $services->set('clock', MockClock::class)->args(['2026-01-01 12:00:00'])->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('home', '/')->controller([$this, 'home']);
        $routes->add('login', '/login')->controller([$this, 'home']);
        $routes->add('logout', '/logout');
        $routes->add('forms', '/forms/{name}')->controller([$this, 'forms']);
        $routes->add('token', '/token')->controller([$this, 'token']);
        $routes->import('../../config/routes.php');
    }
}
