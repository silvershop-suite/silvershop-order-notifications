<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Tests\Service;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Stands in for silvershop-suite/invoicing's "Email the invoice to the customer when it is issued" setting.
 */
class InvoiceSettingsTestExtension extends Extension implements TestOnly
{
    private static array $db = [
        'InvoiceEmailOnIssue' => 'Boolean',
    ];
}
