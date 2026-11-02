<?php

declare (strict_types=1);
namespace MoeVibeVendor\League\Event;

use MoeVibeVendor\Psr\EventDispatcher\EventDispatcherInterface;
interface EventDispatchingListenerRegistry extends ListenerRegistry, EventDispatcherInterface
{
}
