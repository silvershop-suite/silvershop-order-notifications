<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Tests\Extension;

use RuntimeException;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Makes an order's save fail during the status change, after this module noted it: like a database error or a
 * module that refuses the change.
 */
class FailingStatusChangeExtension extends Extension implements TestOnly
{
    public static bool $fail = false;

    public function onStatusChange($fromStatus, $toStatus): void
    {
        if (self::$fail) {
            throw new RuntimeException('The save fails');
        }
    }
}
