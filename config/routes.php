<?php

declare(strict_types=1);

use Stijnhau\ModerationBundle\Service\Impersonation;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/** Where impersonating starts and stops. The firewall's switch_user answers it, so there is no controller. */
return static function (RoutingConfigurator $routes): void {
    $routes->add(Impersonation::ROUTE, '/impersonate')->methods(['POST']);
};
