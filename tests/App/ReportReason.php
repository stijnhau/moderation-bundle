<?php

declare(strict_types=1);

namespace Stijnhau\ModerationBundle\Tests\App;

enum ReportReason: string
{
    case Spam = 'spam';
    case Abuse = 'abuse';
}
