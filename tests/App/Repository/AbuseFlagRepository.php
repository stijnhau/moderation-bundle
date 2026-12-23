<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Tests\App\Repository;

use Doctrine\Persistence\ManagerRegistry;
use Stijnhau\ModerationBundle\Repository\AbstractAbuseFlagRepository;
use Stijnhau\ModerationBundle\Tests\App\Entity\AbuseFlag;

/**
 * @extends AbstractAbuseFlagRepository<AbuseFlag>
 */
class AbuseFlagRepository extends AbstractAbuseFlagRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AbuseFlag::class);
    }
}
