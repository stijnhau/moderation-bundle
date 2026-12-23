<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Stijnhau\ModerationBundle\Model\AbstractReport;
use Stijnhau\ModerationBundle\Tests\App\ReportReason;
use Stijnhau\ModerationBundle\Tests\App\Repository\ReportRepository;

#[ORM\Entity(repositoryClass: ReportRepository::class)]
class Report extends AbstractReport
{
    public function getReason(): ReportReason
    {
        return ReportReason::from($this->reason);
    }
}
