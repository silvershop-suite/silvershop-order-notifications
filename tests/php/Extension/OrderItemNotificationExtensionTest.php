<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Tests\Extension;

use SilverShop\Model\OrderItem;
use SilverStripe\Dev\SapphireTest;

/**
 * The details below a line in the {ItemsTable}: from other modules through the hook, printed as text.
 */
class OrderItemNotificationExtensionTest extends SapphireTest
{
    protected static $required_extensions = [
        OrderItem::class => [LineDetailTestExtension::class],
    ];

    public function testDetailsFromTheHookArePrintedAsText(): void
    {
        $details = OrderItem::create()->OrderNotificationLineDetails();

        $this->assertSame(['Engraving: “<3 Sam”'], $details->column('Text'));
        $this->assertSame('Engraving: “&lt;3 Sam”', $details->first()->obj('Text')->forTemplate());
    }
}
