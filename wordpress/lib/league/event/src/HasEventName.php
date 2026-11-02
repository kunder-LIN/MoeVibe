<?php

declare (strict_types=1);
namespace MoeVibeVendor\League\Event;

interface HasEventName
{
    public function eventName(): string;
}
