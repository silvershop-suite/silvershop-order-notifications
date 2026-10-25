<?php

declare(strict_types=1);

namespace SilverShop\OrderNotifications\Extension;

use SilverStripe\Core\Extension;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\FieldList;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Adds a global "send order-status emails" kill-switch to Settings → Shop. Per-status copy and toggles live
 * in the {@link \SilverShop\OrderNotifications\Admin\OrderNotificationAdmin} list; this is the single on/off
 * for the whole feature. Defaults to on.
 *
 * @extends Extension<SiteConfig>
 */
class OrderNotificationsSiteConfigExtension extends Extension
{
    private static array $db = [
        'OrderNotificationsEnabled' => 'Boolean(1)',
    ];

    public function updateCMSFields(FieldList $fields): void
    {
        $fields->addFieldToTab(
            'Root.Shop',
            CheckboxField::create(
                'OrderNotificationsEnabled',
                _t(self::class . '.ENABLED', 'Send configurable order-status emails')
            )->setDescription(_t(
                self::class . '.ENABLED_DESC',
                'Global kill-switch for the order-status notification emails. Individual statuses are '
                . 'configured under Order emails.'
            ))
        );
    }
}
