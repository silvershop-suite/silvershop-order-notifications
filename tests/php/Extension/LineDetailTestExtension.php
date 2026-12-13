<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Tests\Extension;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Adds a line detail the way another module would (a bundle's contents, a measure).
 */
class LineDetailTestExtension extends Extension implements TestOnly
{
    /**
     * @param list<string> $details
     */
    protected function updateOrderNotificationLineDetails(array &$details): void
    {
        $details[] = 'Engraving: “<3 Sam”';
    }
}
