<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Stijnhau\ModerationBundle\Model\AbstractAuditLogEntry;

#[ORM\Entity]
class AuditLogEntry extends AbstractAuditLogEntry
{
}
