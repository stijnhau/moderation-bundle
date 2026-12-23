<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Stijnhau\ModerationBundle\Model\AbstractAbuseFlag;
use Stijnhau\ModerationBundle\Tests\App\Repository\AbuseFlagRepository;

#[ORM\Entity(repositoryClass: AbuseFlagRepository::class)]
class AbuseFlag extends AbstractAbuseFlag
{
}
