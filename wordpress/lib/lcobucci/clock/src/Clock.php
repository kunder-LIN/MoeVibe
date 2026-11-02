<?php

declare (strict_types=1);
namespace MoeVibeVendor\Lcobucci\Clock;

use DateTimeImmutable;
use MoeVibeVendor\Psr\Clock\ClockInterface;
interface Clock extends ClockInterface
{
    public function now(): DateTimeImmutable;
}
