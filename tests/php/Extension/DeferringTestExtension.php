<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Tests\Extension;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Stands in for a more specific module that sends the customer its own email for some orders, like click-and-collect's
 * "ready to collect" for a pickup order.
 */
class DeferringTestExtension extends Extension implements TestOnly
{
    public static bool $isHandled = false;

    public function IsHandledElsewhere(): bool
    {
        return self::$isHandled;
    }
}
